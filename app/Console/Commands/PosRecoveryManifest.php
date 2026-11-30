<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class PosRecoveryManifest extends Command
{
    protected $signature = 'pos:recovery-manifest
                            {--expect-database= : Exact configured database name or SQLite file path}
                            {--expect-image-root= : Existing Laravel private local-storage root}
                            {--output= : Write a new JSON manifest to this file}
                            {--compare= : Compare to a saved manifest without writing}';

    protected $description = 'Read-only POS recovery check of business rows and private product images';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function handle(): int
    {
        $db = DB::connection();
        $expectedDatabase = (string) $this->option('expect-database');
        $compare = (string) $this->option('compare');
        $output = (string) $this->option('output');
        $expectedRoot = $this->directory((string) $this->option('expect-image-root'));
        $configuredRoot = $this->directory(Storage::disk('local')->path(''));

        if ($expectedDatabase === '' || $db->getDatabaseName() !== $expectedDatabase) {
            $this->error('Database guard failed. Check the loaded Laravel database configuration.');
            return self::FAILURE;
        }
        if ($expectedRoot === null || $configuredRoot === null
            || (DIRECTORY_SEPARATOR === '\\' ? strcasecmp($expectedRoot, $configuredRoot) !== 0 : $expectedRoot !== $configuredRoot)) {
            $this->error('Storage guard failed. Check the loaded private storage path.');
            return self::FAILURE;
        }
        if (($compare !== '') === ($output !== '')) {
            $this->error('Use exactly one of --output or --compare.');
            return self::FAILURE;
        }

        try {
            $tables = $db->getSchemaBuilder()->getTableListing(null, false);
            if (array_diff(['migrations', 'users', 'pos_products'], $tables) !== []) {
                throw new RuntimeException('Required POS tables are absent.');
            }
            $tables = array_values(array_filter($tables, fn (string $table) =>
                str_starts_with($table, 'pos_') || in_array($table, ['users', 'migrations'], true)));
            sort($tables, SORT_STRING);

            $manifest = ['format' => 1, 'tables' => [], 'images' => []];
            foreach ($tables as $table) {
                $query = $db->table($table);
                $primary = collect($db->getSchemaBuilder()->getIndexes($table))->firstWhere('primary', true);
                if (empty($primary['columns'])) {
                    throw new RuntimeException('A POS table is missing its primary key: '.$table);
                }
                foreach ($primary['columns'] as $column) {
                    $query->orderBy($column);
                }

                $hash = hash_init('sha256');
                $count = 0;
                foreach ($query->lazy(500) as $row) {
                    $fields = (array) $row;
                    ksort($fields, SORT_STRING);
                    hash_update($hash, json_encode($fields, self::JSON)."\n");
                    $count++;
                }
                $manifest['tables'][$table] = ['rows' => $count, 'sha256' => hash_final($hash)];
            }

            $directory = $configuredRoot.DIRECTORY_SEPARATOR.'pos-product-images';
            if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
                throw new RuntimeException('The product-image path is not a regular directory.');
            }
            if (is_dir($directory)) {
                foreach (new FilesystemIterator($directory) as $image) {
                    if ($image->isLink() || !$image->isFile()) {
                        throw new RuntimeException('Unexpected item in the product-image folder.');
                    }
                    $digest = hash_file('sha256', $image->getPathname());
                    if ($digest === false) {
                        throw new RuntimeException('A product image could not be read.');
                    }
                    $manifest['images']['pos-product-images/'.$image->getFilename()] = $digest;
                }
                ksort($manifest['images'], SORT_STRING);
            }
            foreach ($db->table('pos_products')->whereNotNull('image_path')->select('id', 'image_path')->orderBy('id')->lazy(500) as $product) {
                if (!array_key_exists($product->image_path, $manifest['images'])) {
                    throw new RuntimeException('Missing a referenced image for product #'.$product->id.'.');
                }
            }

            if ($compare !== '') {
                $contents = @file_get_contents($compare);
                if ($contents === false) {
                    throw new RuntimeException('Could not read the saved manifest.');
                }
                $saved = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($saved) || ($saved['format'] ?? null) !== 1) {
                    throw new RuntimeException('Unrecognized saved manifest format.');
                }
                if (($saved['tables'] ?? null) !== $manifest['tables']) {
                    throw new RuntimeException('POS database rows differ from the backup manifest.');
                }
                if (($saved['images'] ?? null) !== $manifest['images']) {
                    throw new RuntimeException('Product image files differ from the backup manifest.');
                }
                $this->info('Restored business rows and private product images match the backup manifest.');
            } else {
                $this->writeNew($output, json_encode($manifest, self::JSON | JSON_PRETTY_PRINT)."\n");
                $this->info('POS manifest saved. Keep it with this backup, not in Git.');
            }

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            // Query exceptions can include connection details; keep them out of runbook output.
            $this->error($error instanceof \Illuminate\Database\QueryException
                ? 'The POS database could not be read. Check the connection and table privileges locally.'
                : $error->getMessage());
            return self::FAILURE;
        } catch (Throwable) {
            $this->error('The recovery manifest could not be generated or read.');
            return self::FAILURE;
        }
    }

    private function directory(string $path): ?string
    {
        if ($path === '' || !is_dir($path) || ($absolute = realpath($path)) === false) {
            return null;
        }

        return $absolute;
    }

    private function writeNew(string $output, string $contents): void
    {
        $file = @fopen($output, 'xb');
        if ($file === false) {
            throw new RuntimeException('Could not create the manifest. Choose a new file in a writable backup folder.');
        }
        $written = fwrite($file, $contents);
        $closed = fclose($file);
        if ($written !== strlen($contents) || !$closed) {
            @unlink($output);
            throw new RuntimeException('Could not finish writing the manifest.');
        }
    }
}
