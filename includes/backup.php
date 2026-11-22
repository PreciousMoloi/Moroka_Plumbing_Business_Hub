<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * Backups
 * -------
 * A backup is a .zip file in storage/backups containing:
 *   database.sql   - full SQL dump (can also be imported with phpMyAdmin)
 *   proofs/...     - every proof-of-payment file
 *   manifest.json  - row count and checksum of every table, SHA-256 of every file
 *
 * A restore test loads the newest backup into a SEPARATE database and checks every
 * table's row count and checksum, and every file's SHA-256, against the manifest.
 */

const BACKUP_FILE_PATTERN = '/^moroka-backup-\d{8}-\d{6}-[a-f0-9]{6}\.zip$/';
// Security tables: their structure is backed up but their rows are not.
const BACKUP_SKIP_DATA = ['login_attempts', 'password_resets'];

function backup_tables(PDO $pdo): array
{
    if (db_driver($pdo) === 'sqlite') {
        $sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
    return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

function quote_ident(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Unexpected table or column name.');
    }
    return '`' . $name . '`';
}

/** CREATE statements for a table (plus its indexes on SQLite). */
function table_create_sql(PDO $pdo, string $table): array
{
    if (db_driver($pdo) === 'sqlite') {
        $s = $pdo->prepare("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type = 'index', name");
        $s->execute([$table]);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    }
    $row = $pdo->query('SHOW CREATE TABLE ' . quote_ident($table))->fetch(PDO::FETCH_NUM);
    return [$row[1]];
}

/** Reads every row of a table in primary-key order. */
function table_rows(PDO $pdo, string $table): PDOStatement
{
    return $pdo->query('SELECT * FROM ' . quote_ident($table) . ' ORDER BY 1');
}

/** Same checksum is computed when backing up and after restoring, so any difference is caught. */
function row_fingerprint(array $row): string
{
    $parts = [];
    foreach ($row as $col => $v) {
        $parts[] = $col . '=' . ($v === null ? "\0NULL" : (string)$v);
    }
    return implode("\x1F", $parts);
}

function table_checksum(PDO $pdo, string $table): array
{
    $ctx = hash_init('sha256');
    $rows = 0;
    foreach (table_rows($pdo, $table) as $row) {
        hash_update($ctx, row_fingerprint(normalise_row($row)) . "\x1E");
        $rows++;
    }
    return ['rows' => $rows, 'checksum' => hash_final($ctx)];
}

/** Normalises values so MySQL native types and their restored copies compare equal. */
function normalise_row(array $row): array
{
    foreach ($row as $k => $v) {
        if (is_float($v)) {
            $row[$k] = rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
        } elseif (is_bool($v)) {
            $row[$k] = $v ? '1' : '0';
        } elseif ($v !== null) {
            $row[$k] = (string)$v;
            if (is_numeric($row[$k]) && str_contains($row[$k], '.')) {
                $row[$k] = rtrim(rtrim($row[$k], '0'), '.');
            }
        }
    }
    return $row;
}

/** Builds the SQL dump and the manifest from one consistent snapshot of the database. */
function build_dump(PDO $pdo): array
{
    $isSqlite = db_driver($pdo) === 'sqlite';
    $manifestTables = [];
    $out = "-- Moroka Plumbing Business Hub backup\n-- Generated " . date('c') . "\n";
    $out .= $isSqlite ? "PRAGMA foreign_keys=OFF;\n" : "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n";

    $pdo->beginTransaction(); // InnoDB gives a consistent snapshot for every read in this transaction
    try {
        foreach (backup_tables($pdo) as $table) {
            $out .= "\nDROP TABLE IF EXISTS " . quote_ident($table) . ";\n";
            foreach (table_create_sql($pdo, $table) as $create) {
                $out .= $create . ";\n";
            }
            $ctx = hash_init('sha256');
            $count = 0;
            if (!in_array($table, BACKUP_SKIP_DATA, true)) {
                foreach (table_rows($pdo, $table) as $row) {
                    $cols = implode(',', array_map('quote_ident', array_keys($row)));
                    $vals = [];
                    foreach ($row as $v) {
                        $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
                    }
                    $out .= 'INSERT INTO ' . quote_ident($table) . " ({$cols}) VALUES (" . implode(',', $vals) . ");\n";
                    hash_update($ctx, row_fingerprint(normalise_row($row)) . "\x1E");
                    $count++;
                }
            }
            $manifestTables[$table] = ['rows' => $count, 'checksum' => hash_final($ctx)];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $out .= $isSqlite ? "PRAGMA foreign_keys=ON;\n" : "SET FOREIGN_KEY_CHECKS=1;\n";
    return [$out, $manifestTables];
}

/** Creates a backup zip and returns its file name. */
function create_backup(PDO $pdo, array $config): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is required for backups.');
    }
    [$sql, $tables] = build_dump($pdo);
    $dir = storage_dir($config, 'backups');
    $name = 'moroka-backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
    $tmp = $dir . '/.tmp-' . $name;

    $files = [];
    $proofDir = $config['storage_path'] . '/proofs';
    if (is_dir($proofDir)) {
        foreach (scandir($proofDir) ?: [] as $f) {
            if (preg_match(PROOF_FILE_PATTERN, $f)) {
                $files['proofs/' . $f] = hash_file('sha256', $proofDir . '/' . $f);
            }
        }
    }
    ksort($files);
    $manifest = [
        'app' => 'moroka-plumbing-business-hub',
        'format' => 2,
        'created_at' => date('c'),
        'driver' => db_driver($pdo),
        'sql_sha256' => hash('sha256', $sql),
        'tables' => $tables,
        'files' => $files,
    ];

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the backup file.');
    }
    $zip->addFromString('database.sql', $sql);
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    foreach (array_keys($files) as $entry) {
        $zip->addFile($proofDir . '/' . basename($entry), $entry);
    }
    $password = (string)$config['backup_password'];
    if ($password !== '') {
        $zip->setPassword($password);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (!$zip->setEncryptionIndex($i, ZipArchive::EM_AES_256)) {
                $zip->close();
                @unlink($tmp);
                throw new RuntimeException('This server cannot encrypt zip files. Remove backup_password from config.php.');
            }
        }
    }
    if (!$zip->close()) {
        @unlink($tmp);
        throw new RuntimeException('Could not write the backup file.');
    }
    @chmod($tmp, 0640);
    rename($tmp, $dir . '/' . $name);
    return $name;
}

/** Backup files, newest first: [['name'=>..., 'size'=>..., 'time'=>...], ...] */
function list_backups(array $config): array
{
    $dir = storage_dir($config, 'backups');
    $list = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match(BACKUP_FILE_PATTERN, $f)) {
            $list[] = ['name' => $f, 'size' => (int)filesize($dir . '/' . $f), 'time' => (int)filemtime($dir . '/' . $f)];
        }
    }
    // File names start with the date and time, so sorting by name sorts by age.
    usort($list, fn($a, $b) => strcmp($b['name'], $a['name']));
    return $list;
}

/** Deletes the oldest backups so only the newest backup_keep remain. Returns how many were deleted. */
function prune_backups(array $config): int
{
    $deleted = 0;
    foreach (array_slice(list_backups($config), $config['backup_keep']) as $old) {
        if (@unlink($config['storage_path'] . '/backups/' . $old['name'])) {
            $deleted++;
        }
    }
    return $deleted;
}

function backup_path(array $config, string $name): ?string
{
    if (!preg_match(BACKUP_FILE_PATTERN, $name)) {
        return null;
    }
    $path = $config['storage_path'] . '/backups/' . $name;
    return is_file($path) ? $path : null;
}

/**
 * Splits a SQL dump into statements. Understands quoted strings, `identifiers`, and -- comments,
 * so semicolons inside data never split a statement.
 */
function split_sql(string $sql, bool $backslashEscapes): array
{
    $statements = [];
    $current = '';
    $len = strlen($sql);
    $quote = null;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($quote !== null) {
            $current .= $ch;
            if ($backslashEscapes && $ch === '\\' && $quote !== '`' && $i + 1 < $len) {
                $current .= $sql[++$i];
            } elseif ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $current .= $sql[++$i]; // doubled quote inside a string
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $len : $end;
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
            $current .= $ch;
            continue;
        }
        if ($ch === ';') {
            if (trim($current) !== '') {
                $statements[] = trim($current);
            }
            $current = '';
            continue;
        }
        $current .= $ch;
    }
    if ($quote !== null) {
        throw new RuntimeException('The backup SQL is incomplete (unterminated string).');
    }
    if (trim($current) !== '') {
        $statements[] = trim($current);
    }
    return $statements;
}

/** Opens a backup zip and checks it against its manifest. Returns [manifest, sql, zip]. */
function open_backup(string $path, array $config): array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('The backup file cannot be opened.');
    }
    if ((string)$config['backup_password'] !== '') {
        $zip->setPassword((string)$config['backup_password']);
    }
    $manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
    $sql = $zip->getFromName('database.sql');
    if (!is_array($manifest) || ($manifest['app'] ?? '') !== 'moroka-plumbing-business-hub' || !is_string($sql)) {
        throw new RuntimeException('The backup is missing its manifest or database (wrong password?).');
    }
    if (!hash_equals((string)$manifest['sql_sha256'], hash('sha256', $sql))) {
        throw new RuntimeException('database.sql does not match its checksum: the backup is damaged.');
    }
    foreach (($manifest['files'] ?? []) as $entry => $sha) {
        $data = $zip->getFromName((string)$entry);
        if ($data === false || !hash_equals((string)$sha, hash('sha256', $data))) {
            throw new RuntimeException("{$entry} is missing or damaged in the backup.");
        }
    }
    return [$manifest, $sql, $zip];
}

/**
 * Loads a backup into $target (all existing tables there are dropped first), then verifies every
 * table's row count and checksum. If $proofsDir is given, the proof files are restored into it.
 * Returns a report: ['ok' => bool, 'tables' => n, 'rows' => n, 'files' => n, 'problems' => [...]]
 */
function restore_backup(string $path, PDO $target, array $config, ?string $proofsDir = null): array
{
    [$manifest, $sql, $zip] = open_backup($path, $config);
    $driver = db_driver($target);
    if (($manifest['driver'] ?? '') !== $driver) {
        throw new RuntimeException('This backup was made from a ' . $manifest['driver'] . ' database and cannot be restored into ' . $driver . '.');
    }

    // Start from an empty database.
    if ($driver === 'sqlite') {
        $target->exec('PRAGMA foreign_keys=OFF');
    } else {
        $target->exec('SET FOREIGN_KEY_CHECKS=0');
    }
    foreach (backup_tables($target) as $t) {
        $target->exec('DROP TABLE IF EXISTS ' . quote_ident($t));
    }
    foreach (split_sql($sql, $driver === 'mysql') as $statement) {
        $target->exec($statement);
    }
    if ($driver === 'sqlite') {
        $target->exec('PRAGMA foreign_keys=ON');
    } else {
        $target->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    $problems = [];
    $rows = 0;
    $restoredTables = backup_tables($target);
    foreach ($manifest['tables'] as $table => $expected) {
        if (!in_array($table, $restoredTables, true)) {
            $problems[] = "Table {$table} is missing after restore.";
            continue;
        }
        $actual = table_checksum($target, $table);
        $rows += $actual['rows'];
        if ($actual['rows'] !== (int)$expected['rows']) {
            $problems[] = "Table {$table}: expected {$expected['rows']} rows, found {$actual['rows']}.";
        } elseif (!hash_equals((string)$expected['checksum'], $actual['checksum'])) {
            $problems[] = "Table {$table}: data does not match the backup checksum.";
        }
    }

    $fileCount = 0;
    if ($proofsDir !== null) {
        foreach (($manifest['files'] ?? []) as $entry => $sha) {
            $base = basename((string)$entry);
            if (!preg_match(PROOF_FILE_PATTERN, $base) || $entry !== 'proofs/' . $base) {
                $problems[] = "Skipped unexpected file {$entry}.";
                continue;
            }
            $data = $zip->getFromName((string)$entry);
            file_put_contents($proofsDir . '/' . $base, $data);
            @chmod($proofsDir . '/' . $base, 0640);
            $fileCount++;
        }
    } else {
        $fileCount = count($manifest['files'] ?? []);
    }
    $zip->close();

    return [
        'ok' => $problems === [],
        'tables' => count($manifest['tables']),
        'rows' => $rows,
        'files' => $fileCount,
        'problems' => $problems,
    ];
}

/** True when the restore-test database is configured. */
function restore_test_configured(array $config): bool
{
    $r = $config['restore_test'];
    if (!is_array($r) || $r === []) {
        return false;
    }
    return ($r['db_driver'] ?? $config['db_driver']) === 'sqlite' ? !empty($r['db_path']) : !empty($r['db_name']);
}

/** Restores a backup (default: the newest) into the restore-test database and records the result. */
function run_restore_test(PDO $pdo, array $config, ?string $name = null): array
{
    try {
        if (!restore_test_configured($config)) {
            throw new RuntimeException('No restore-test database is set up in config.php (restore_test).');
        }
        $rc = array_merge(['db_driver' => $config['db_driver'], 'db_host' => $config['db_host'],
            'db_user' => $config['db_user'], 'db_pass' => $config['db_pass']], $config['restore_test']);
        $same = $rc['db_driver'] === 'sqlite'
            ? realpath((string)$rc['db_path']) !== false && realpath((string)$rc['db_path']) === realpath((string)$config['db_path'])
            : ($rc['db_name'] === $config['db_name'] && $rc['db_host'] === $config['db_host']);
        if ($same) {
            throw new RuntimeException('The restore-test database must be different from the live database.');
        }
        $name ??= (list_backups($config)[0]['name'] ?? null);
        $path = $name !== null ? backup_path($config, $name) : null;
        if ($path === null) {
            throw new RuntimeException('There is no backup to test yet.');
        }
        $report = restore_backup($path, db_connect($rc), $config);
        $report['backup'] = $name;
        $report['message'] = $report['ok']
            ? "Restored {$name} into the test database: {$report['tables']} tables, {$report['rows']} rows and {$report['files']} files all match."
            : 'Restore test FAILED for ' . $name . ': ' . implode(' ', $report['problems']);
    } catch (Throwable $e) {
        $report = ['ok' => false, 'backup' => $name ?? null, 'message' => 'Restore test FAILED: ' . $e->getMessage()];
    }
    status_set($pdo, 'restore_test', json_encode(['ok' => $report['ok'], 'message' => $report['message'], 'at' => time()]));
    return $report;
}

/**
 * Makes a backup if the last one is older than backup_interval_hours (or $force), keeps only the
 * newest backup_keep files, then runs a restore test if one is configured.
 * A lock file stops two runs overlapping. Returns a list of messages.
 */
function run_scheduled_jobs(PDO $pdo, array $config, bool $force = false): array
{
    $lock = fopen(storage_dir($config, 'locks') . '/backup.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['Another backup is already running.'];
    }
    $messages = [];
    try {
        if (!$force && !backup_due($pdo, $config)) {
            return ['No backup due yet.'];
        }
        try {
            $name = create_backup($pdo, $config);
            $pruned = prune_backups($config);
            status_set($pdo, 'backup', json_encode(['ok' => true, 'message' => "Created {$name}.", 'file' => $name, 'at' => time()]));
            $messages[] = "Backup created: {$name}" . ($pruned ? " ({$pruned} old backup(s) removed)" : '');
        } catch (Throwable $e) {
            status_set($pdo, 'backup', json_encode(['ok' => false, 'message' => 'Backup FAILED: ' . $e->getMessage(), 'at' => time()]));
            return ['Backup FAILED: ' . $e->getMessage()];
        }
        if (restore_test_configured($config)) {
            $messages[] = run_restore_test($pdo, $config, $name)['message'];
        } else {
            $messages[] = 'Restore test skipped: no restore_test database configured.';
        }
        return $messages;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function backup_due(PDO $pdo, array $config): bool
{
    $last = status_get($pdo, 'backup');
    $info = $last ? json_decode((string)$last['value'], true) : null;
    // Retry failed backups after an hour rather than on every page load.
    $interval = !empty($info['ok']) ? $config['backup_interval_hours'] * 3600 : 3600;
    return !$last || time() - (int)$last['updated_at'] >= $interval;
}
