<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class PosLocalBackup
{
    public function create(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new PosBackupFailure('Invalid backup reference.');
        }

        return PosBackupGate::run(true, fn () => $this->save($id));
    }

    private function save(string $id): array
    {
        $source = $this->dumpSource();
        ['database' => $database, 'options' => $options] = $source;
        $directory = $this->existingPath(config('pos.backup.directory'), true, 'Set POS_BACKUP_DIRECTORY to an existing private local folder.');
        if ($this->within($options, $directory)) {
            throw new PosBackupFailure('Keep the client options file outside the backup folder.');
        }
        $media = realpath(Storage::disk('local')->path(''));
        if ($media === false || $this->within($directory, $media) || $this->within($media, $directory)
            || $this->within($options, $media)) {
            throw new PosBackupFailure('Keep the backup folder and client options separate from POS product-image storage.');
        }
        foreach ([realpath(base_path()), realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? base_path()))] as $root) {
            if ($root !== false && ($this->within($directory, $root) || $this->within($root, $directory) || $this->within($options, $root))) {
                throw new PosBackupFailure('The backup folder and client options must be outside the POS checkout and web root.');
            }
        }

        $name = 'pos-backup-'.strtolower($id);
        $final = $directory.DIRECTORY_SEPARATOR.$name;
        if (is_dir($final) && ! is_link($final) && is_file($final.'/backup.json')) {
            $existing = json_decode((string) file_get_contents($final.'/backup.json'), true);
            if (is_array($existing) && ($existing['name'] ?? null) === $name && is_string($existing['saved_at'] ?? null)
                && is_file($final.'/database.sql') && is_file($final.'/database.sha256')
                && is_file($final.'/manifest.json') && is_dir($final.'/pos-product-images')) {
                return ['name' => $name, 'saved_at' => (string) $existing['saved_at'], 'directory' => $final, 'reused' => true];
            }
        }
        if (file_exists($final) || is_link($final)) {
            throw new PosBackupFailure('An existing backup entry conflicts with this request. Start a new backup.');
        }

        $stage = $directory.DIRECTORY_SEPARATOR.'.'.$name.'-'.Str::random(12).'.partial';
        if (! @mkdir($stage, 0700)) {
            throw new PosBackupFailure('Could not create a private staging folder. Check backup folder permissions.');
        }
        try {
            $sql = $stage.'/database.sql';
            $this->writeSql($sql, $source);

            $manifest = $stage.'/manifest.json';
            if (Artisan::call('pos:recovery-manifest', [
                '--expect-database' => $database, '--expect-image-root' => $media, '--output' => $manifest,
            ]) !== 0) {
                throw new PosBackupFailure('The backup manifest could not be created. Check access to all product images and follow the command-line guide.');
            }
            @chmod($manifest, 0600);
            $data = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            if (! mkdir($stage.'/pos-product-images', 0700)) {
                throw new PosBackupFailure('The backup image folder could not be created.');
            }
            foreach ($data['images'] as $path => $digest) {
                if (! preg_match('~\Apos-product-images/[A-Za-z0-9]{40}\.(?:jpe?g|png|webp)\z~', $path)
                    || ! @copy($media.DIRECTORY_SEPARATOR.$path, $stage.'/'.$path)
                    || hash_file('sha256', $stage.'/'.$path) !== $digest) {
                    throw new PosBackupFailure('Product image backup did not match the manifest. No complete backup was saved.');
                }
                @chmod($stage.'/'.$path, 0600);
            }
            $sha = hash_file('sha256', $sql);
            $created = ['name' => $name, 'saved_at' => now()->toIso8601String()];
            if ($sha === false || file_put_contents($stage.'/database.sha256', $sha."\n") !== 65) {
                throw new PosBackupFailure('Could not save the database checksum.');
            }
            $metadata = json_encode($created, JSON_THROW_ON_ERROR)."\n";
            if (file_put_contents($stage.'/backup.json', $metadata) !== strlen($metadata)) {
                throw new PosBackupFailure('Could not save the backup metadata.');
            }
            if (! @rename($stage, $final)) {
                throw new PosBackupFailure('Could not move the validated backup into its final folder.');
            }

            return $created + ['directory' => $final, 'reused' => false];
        } finally {
            if (is_dir($stage)) {
                File::deleteDirectory($stage);
            }
        }
    }

    public function prepareSqlDownload(): string
    {
        return PosBackupGate::run(true, function (): string {
            $source = $this->dumpSource();
            $temp = realpath(sys_get_temp_dir());
            $media = realpath(Storage::disk('local')->path(''));
            if ($temp === false || $this->inAppOrWebRoot($temp) || ($media !== false && $this->within($temp, $media))) {
                throw new PosBackupFailure('Configure a private PHP temporary directory outside the POS checkout and web root.');
            }

            // tempnam atomically reserves an owner-only file on POSIX. Windows inherits the private PHP temp ACL.
            $sql = @tempnam($temp, 'pos-sql-');
            if ($sql === false || ! $this->within($sql, $temp)) {
                if ($sql !== false) {
                    @unlink($sql);
                }
                throw new PosBackupFailure('Could not create a private temporary SQL file. Check PHP temporary directory permissions.');
            }
            try {
                $this->writeSql($sql, $source);
                if (filesize($sql) > 128 * 1024 * 1024) {
                    throw new PosBackupFailure('This database is too large for browser download. Use the command-line backup guide.');
                }

                return $sql;
            } catch (\Throwable $error) {
                @unlink($sql);

                throw $error;
            }
        });
    }

    private function dumpSource(): array
    {
        $db = DB::connection();
        $database = $db->getDatabaseName();
        $host = $db->getConfig('host');
        $port = $db->getConfig('port');
        if ($db->getDriverName() !== 'mysql' && $db->getDriverName() !== 'mariadb') {
            throw new PosBackupFailure('The Backup button requires a local MySQL or MariaDB database.');
        }
        if (! is_string($database) || ! preg_match('/\A[A-Za-z0-9_]+\z/', $database)
            || ! in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || ! filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || $db->getConfig('unix_socket')) {
            throw new PosBackupFailure('Use a local TCP database with a schema name containing only letters, digits and underscores.');
        }

        $options = $this->existingPath(config('pos.backup.client_options'), false, 'Set POS_BACKUP_CLIENT_OPTIONS to a private MySQL client options file.');
        $binary = $this->existingPath(config('pos.backup.dump_binary'), false, 'Set POS_BACKUP_DUMP_BINARY to the matching dump executable.');
        if (DIRECTORY_SEPARATOR !== '\\' && ((fileperms($options) ?: 0) & 0077) !== 0) {
            throw new PosBackupFailure('Restrict the client options file to its owner (chmod 600).');
        }
        $this->verifyClientOptions($options);
        $media = realpath(Storage::disk('local')->path(''));
        if ($this->inAppOrWebRoot($options) || ($media !== false && $this->within($options, $media))) {
            throw new PosBackupFailure('The client options file must be outside the POS checkout, web root and product-image storage.');
        }

        return compact('database', 'host', 'port', 'options', 'binary');
    }

    private function writeSql(string $sql, array $source): void
    {
        ['database' => $database, 'host' => $host, 'port' => $port, 'options' => $options, 'binary' => $binary] = $source;
        $args = [$binary, '--defaults-file='.$options, '--protocol=TCP', '--host='.$host, '--port='.$port,
            '--single-transaction', '--quick', '--skip-add-drop-table', '--hex-blob',
            '--default-character-set=utf8mb4', '--result-file='.$sql];
        $server = strtolower((string) DB::selectOne('SELECT VERSION() AS pos_version')->pos_version);
        if (! str_contains($server, 'mariadb')) {
            $args[] = '--no-tablespaces';
            $args[] = '--set-gtid-purged=OFF';
        }
        $args[] = $database;
        // Do not expose command output, client configuration or secrets to the web response or logs.
        $process = new Process($args, dirname($sql), ['MYSQL_PWD' => false]);
        $process->setTimeout(100)->disableOutput();
        try {
            $process->run();
        } catch (\Throwable) {
            throw new PosBackupFailure('The database dump could not finish. Check the local tool and credentials or use the command-line guide.');
        }
        clearstatcache(true, $sql);
        if (! $process->isSuccessful() || ! is_file($sql) || ! filesize($sql)) {
            throw new PosBackupFailure('The database dump failed. Verify the dump tool matches the server and the backup client can read this schema.');
        }
        @chmod($sql, 0600);
    }

    private function inAppOrWebRoot(string $path): bool
    {
        foreach ([base_path(), public_path(), (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')] as $configured) {
            if ($configured !== '' && ($root = realpath($configured)) !== false && $this->within($path, $root)) {
                return true;
            }
        }

        return false;
    }

    private function verifyClientOptions(string $options): void
    {
        // Only allow a dedicated [client] credential file, not arbitrary dump tool options.
        if (filesize($options) > 16384 || ($lines = @file($options, FILE_IGNORE_NEW_LINES)) === false) {
            throw new PosBackupFailure('The private client options file could not be read.');
        }
        $section = false;
        $keys = [];
        foreach ($lines as $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (! $section && $line === '[client]') {
                $section = true;

                continue;
            }
            if (! $section || ! preg_match('/\A(user|password)\s*=\s*(.*)\z/', $line, $match) || isset($keys[$match[1]])) {
                throw new PosBackupFailure('The client options file must contain only a [client] section with user and password.');
            }
            $keys[$match[1]] = ! in_array(trim($match[2]), ['', '""', "''"], true);
        }
        if (! ($keys['user'] ?? false) || ! ($keys['password'] ?? false)) {
            throw new PosBackupFailure('Use a dedicated password-protected database backup account.');
        }
    }

    private function existingPath(mixed $value, bool $folder, string $message): string
    {
        if (! is_string($value) || ! preg_match('~\A(?:[A-Za-z]:[/\\\\]|/)~', $value)
            || ($path = realpath($value)) === false || ($folder ? ! is_dir($path) : ! is_file($path))) {
            throw new PosBackupFailure($message);
        }

        return $path;
    }

    private function within(string $path, string $root): bool
    {
        $canonical = fn (string $v): string => rtrim(str_replace('\\', '/', DIRECTORY_SEPARATOR === '\\' ? strtolower($v) : $v), '/');
        $path = $canonical($path);
        $root = $canonical($root);

        return $path === $root || str_starts_with($path, $root.'/');
    }
}
