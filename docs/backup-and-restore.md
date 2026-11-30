# POS backup and isolated restore (Windows/XAMPP)

A usable recovery set has **both** the SQL dump and
`storage/app/private/pos-product-images`, captured during the same write pause.
The database stores the image reference, not its bytes. The image directory is
private; do not put it under `public` or run `storage:link` for it.

## One-click SQL download

Use **Settings → Backup & Restore → Download database backup (.sql)**. After
one-time setup, a signed-in operator clicks once. The file goes to the browser's
configured downloads folder (or its Save dialog). It contains the configured
POS database's schema and rows, including saved store logos. It does **not**
include uploaded product image files.
Keep it private and move it out of Downloads to encrypted storage.

- Use the localhost/XAMPP setup in steps 2–3 below for the matching dump
  executable and dedicated read-only client credentials. Set
  `POS_LOCAL_SQL_DOWNLOAD_ENABLED=true` in the backend `.env`, run
  `php artisan config:clear` and restart Laravel. The SQL-only button does not
  need `POS_BACKUP_DIRECTORY` or `POS_LOCAL_BACKUP_ENABLED`.
- Restrict the PHP temporary directory to its service account on Windows;
  it must not be served by the web server. The app makes a temporary file,
  checks the dump completed, sends it only to the signed-in browser and
  removes the temporary file after transfer. No public download link is made.
  Do not enable the button for a hosted, proxied, shared or tunneled POS.
- The POS briefly guards its own write requests during the dump. Pause outside
  writers and schema changes. For a timeout or a dump over 128 MiB, use the
  command-line method. Test SQL by importing it into an empty, isolated
  database. For full recovery including uploaded images use the separate
  full-copy option below.

## Optional: Settings → Backup & Restore → Full recovery copy

This button is off by default. Enable it only on a single-PC POS accessed at
`http://localhost` or `http://127.0.0.1` (with your normal local frontend port).
Do not forward the POS to a public reverse proxy, tunnel or port share.
For a hosted, networked or multi-server POS, use the command-line method below.

1. In the Windows filesystem, create a private encrypted backup destination
   (for example `D:/POS-Backups`) outside XAMPP's web root, app checkout, product
   storage and cloud-sync folders. Restrict access to yourself and the account
   running PHP. Create a separate private config folder for the credential file.
2. Create a local database backup account scoped to this POS schema, with only
   the read/metadata privileges documented by your selected dump client
   (typically `SELECT`, `SHOW VIEW` and `TRIGGER`). Do not reuse a root account.
   In the separate private folder create a plain-text client options file,
   accessible only to the account running PHP and authorized operators. On
   Linux make it mode 600; on Windows restrict the file's ACL. Use UTF-8 without
   BOM and copy neither this file nor its password into any backup.

   ```ini
   [client]
   user=pos_backup
   password="REPLACE_WITH_YOUR_LOCAL_BACKUP_ACCOUNT_PASSWORD"
   ```

3. Point Laravel at the local TCP DB (verify the `DB_HOST`, `DB_PORT` and
   `DB_DATABASE` already in use; leave `DB_SOCKET` empty). In the backend
   `.env`, add the following, adjusting paths to the actual drive and matching
   MariaDB or MySQL dump tool. Run `php artisan config:clear`, then restart
   the backend and local frontend. The backup button requires `APP_ENV=local`
   and PHP process execution (`proc_open`).

   ```dotenv
   POS_LOCAL_BACKUP_ENABLED=true
   POS_BACKUP_DIRECTORY="D:/POS-Backups"
   POS_BACKUP_DUMP_BINARY="D:/xampp/mysql/bin/mysqldump.exe"
   POS_BACKUP_CLIENT_OPTIONS="D:/POS-Private/mysql-backup.cnf"
   ```

4. Pause billing and all outside writers (workers, schedulers, external apps,
   and manual SQL), leaving the POS and DB running for this step. Open
   **Settings → Backup & Restore → Create backup**. Re-enter your current POS
   password, acknowledge the write pause and click **Save backup**. The
   application also blocks new POS write requests while collecting the
   backup. Outside writers cannot be blocked by this button.
5. The screen shows the saved local folder. It includes `database.sql`,
   `database.sha256`, `manifest.json`, and `pos-product-images`. This full-copy action does not send files to the browser. Use that directory as `$backup` in step 2
   below and verify the restore. There is no browser restore/import action.
   For a larger dataset or a timeout, use the command-line method.

The button verifies the copied image bytes and writes a SQL checksum; a save
is **not** a verified restore. No backup is automatically sent anywhere. Keep
retention and a second encrypted copy under your control.

## Before you start

- Identify the exact backend checkout and running database from its local config.
  Confirm the host, port and schema on the database server itself with
  `SELECT DATABASE(), VERSION();`. XAMPP can run MariaDB even if Laravel's
  `DB_CONNECTION` says `mysql`. Use the matching client family/version for dump
  and restore. An XAMPP MariaDB package may call its tools `mysqldump.exe` and
  `mysql.exe`; verify with `--version`.
- Use a private backup drive/folder **outside** the repo, web root and cloud-sync
  folders, using an encrypted volume or encrypted backup vault. The dump includes
  client details and password hashes. Do not email it, upload it to GitHub or
  include a real `.env` in the backup folder. Separately save the production
  configuration/APP_KEY and restore credentials in your approved secret store.
- Pause **all writes**: close POS tabs and stop the application/Apache instance,
  schedulers and workers that can write to the POS or its image folder. Keep the
  database service running. If the DB is shared with another app that writes its
  POS tables, pause that writer too. Capture the frontend/backend Git revisions
  and server version with the backup; review any deployment-specific overrides.
- Use a fresh backup folder every time. In the examples, change the paths, server,
  database and users to match your setup. `--password` prompts at the terminal;
  never put a password in the command line. Check every exit code before moving on.

## 1. Create both pieces of the backup

From PowerShell in the **source Laravel backend** folder. If taking a pre-upgrade
backup, the manifest command can run against the current database before applying
new migrations; the dump and comparison should both use that original schema.

```powershell
$ErrorActionPreference = 'Stop'
$bin = 'D:\xampp\mysql\bin'          # Change to the matching client folder
$sourceDb = 'super_store'             # Set the actual source schema
$sourceHost = '127.0.0.1'
$sourcePort = 3306
$backup = "E:\POS-Backups\$(Get-Date -Format yyyyMMdd-HHmmss)"  # Private, no spaces
$private = (Resolve-Path '.\storage\app\private').Path
$images = Join-Path $private 'pos-product-images'
if (Test-Path -LiteralPath $backup) { throw 'Use a new backup directory.' }
New-Item -ItemType Directory -Path $backup | Out-Null
$sql = Join-Path $backup 'database.sql'

# XAMPP MariaDB example. If available, use mariadb-dump.exe instead:
$dump = Join-Path $bin 'mysqldump.exe'
$extra = @()
# For Oracle MySQL instead, use its own mysqldump.exe and:
# $extra = @('--no-tablespaces', '--set-gtid-purged=OFF')

& $dump --protocol=tcp --host=$sourceHost --port=$sourcePort --user=pos_backup --password `
  --single-transaction --quick --skip-add-drop-table --hex-blob --default-character-set=utf8mb4 `
  @extra "--result-file=$sql" $sourceDb
if ($LASTEXITCODE -ne 0 -or !(Test-Path -LiteralPath $sql) -or (Get-Item -LiteralPath $sql).Length -eq 0) {
    throw 'SQL backup failed. Do not use this recovery set.'
}

$imageBackup = Join-Path $backup 'pos-product-images'
if (Test-Path -LiteralPath $images) {
    Copy-Item -LiteralPath $images -Destination $imageBackup -Recurse
} else {
    New-Item -ItemType Directory -Path $imageBackup | Out-Null
}
php artisan pos:recovery-manifest "--expect-database=$sourceDb" "--expect-image-root=$private" `
  "--output=$(Join-Path $backup 'manifest.json')"
if ($LASTEXITCODE -ne 0) { throw 'Source validation failed. Do not use this recovery set.' }
(Get-FileHash -Algorithm SHA256 -LiteralPath $sql).Hash | Set-Content (Join-Path $backup 'database.sha256')
```

The SQL dump uses `--result-file` rather than piping SQL through PowerShell,
which may change the encoding. Passing the DB name as a positional argument
without `--databases` avoids emitting a source schema selection. The stock POS
does not use stored routines or scheduled DB events; if the deployment added
either, document and back those up separately, and never start them in the drill.
Assume the set is unverified until the restore below succeeds. Once the paired
backup is captured and the source manifest succeeds, resume source POS service.

## 2. Restore into an empty, isolated test setup

1. Use a **separate backend checkout** at the same backed-up revision. Give it
   its own `.env`, APP_KEY, application port and private storage. Disable jobs,
   schedulers and outbound effects. Never point the test backend at the source
   database, source media directory or a shared writable mount. Prefer a
   separate DB server/instance; at minimum, use a new empty schema with a
   dedicated account granted privileges **only** on that schema. Verify the
   target host, schema and engine with `SELECT DATABASE(), VERSION();`, then
   verify zero tables. Do not import into an existing schema.
2. Set `DB_DATABASE`, `DB_HOST`, `DB_PORT`, and test credentials in the test
   checkout only. Remove any stale `DB_URL` or shell DB overrides. Run
   `php artisan config:clear` in the test checkout. Leave the test server
   stopped until the manifest comparison succeeds.
3. Import the trusted SQL and copy the images, with paths set for the test
   checkout. Keep the source entire store dataset private even after restoration.

```powershell
$targetDb = 'super_store_restore_test'
$targetHost = '127.0.0.1'
$targetPort = 3307                    # Example: separate database instance
$client = Join-Path $bin 'mysql.exe'   # Or mariadb.exe if that is its matching name
$restorePrivate = (Resolve-Path '.\storage\app\private').Path
$restoreImages = Join-Path $restorePrivate 'pos-product-images'
if (-not $targetDb.EndsWith('_restore_test') -or $targetDb -eq $sourceDb -or $restorePrivate -eq $private -or (Test-Path -LiteralPath $restoreImages)) {
    throw 'Refusing to use the source or an existing restore image directory.'
}
if ((Get-FileHash -Algorithm SHA256 -LiteralPath $sql).Hash -ne (Get-Content (Join-Path $backup 'database.sha256') -Raw).Trim()) {
    throw 'SQL file checksum mismatch.'
}

# For MariaDB clients that list this option in --help; omit it for Oracle MySQL.
$abortOnError = @('--abort-source-on-error')
$sourceSql = $sql.Replace('\','/')
$tableCount = & $client --protocol=tcp --host=$targetHost --port=$targetPort --user=pos_restore --password `
  --batch --skip-column-names "--database=$targetDb" `
  '--execute=SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
if ($LASTEXITCODE -ne 0 -or "$tableCount" -ne '0') { throw 'Restore target is unavailable or not empty.' }
& $client --protocol=tcp --host=$targetHost --port=$targetPort --user=pos_restore --password `
  --default-character-set=utf8mb4 @abortOnError "--database=$targetDb" "--execute=source $sourceSql"
if ($LASTEXITCODE -ne 0) { throw 'SQL restore failed. Use a fresh empty test schema for a retry.' }

Copy-Item -LiteralPath $imageBackup -Destination $restoreImages -Recurse
php artisan pos:recovery-manifest "--expect-database=$targetDb" "--expect-image-root=$restorePrivate" `
  "--compare=$(Join-Path $backup 'manifest.json')"
if ($LASTEXITCODE -ne 0) { throw 'Restore does not match the backup.' }
php artisan migrate:status
if ($LASTEXITCODE -ne 0) { throw 'Could not check restored migrations.' }
```

The manifest provides deterministic row counts and SHA-256 digests for `pos_*`,
`users` and `migrations`, checks every referenced product image exists, and
compares the image bytes to the source. It does not include volatile sessions
or cache rows in the comparison, dump settings, cover external stores, check
host permissions, or guarantee compatibility across engine versions. The
database guard compares Laravel's loaded database name, not the network host;
manually confirm the host and use narrowly scoped test credentials.

## 3. Smoke-test the restored copy

Only the restore instance should be running on the drill ports. Point the test
frontend directly at that API using `POS_API_BASE_URL` (or use a test dev proxy).
Do not use a production frontend tab. Sign in freshly and
check the product list and image thumbnail, purchase detail/paid/due, recent sale
and refund totals, cash drawer closing, reports and receipt size. Check that a
new **test** sale and refund update the **test** stock and drawer, not the source.
Run any new migrations on the restored solution only **after** the equivalence
check if this drill is also preparing a software upgrade. Never reseed the
restored operational data.

Log date, scope, database version, backup hashes, completion time and smoke-test
results privately. Retain a verified, separate encrypted copy subject to your
data retention policy. Remove the disposable test copy and any temporary dumps
according to that policy. This procedure does not switch the live POS over to
the test restore.

Reference: [MariaDB dump](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump),
[MariaDB client](https://mariadb.com/docs/server/clients-and-utilities/mariadb-client/mariadb-command-line-client),
[MySQL dump](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html).
