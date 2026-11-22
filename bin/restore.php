<?php
declare(strict_types=1);

/*
 * Disaster recovery: restore a backup into the LIVE database and proofs folder.
 *
 *   php bin/restore.php --list
 *   php bin/restore.php --file=moroka-backup-20261113-020000-abc123.zip --yes
 *
 * A safety backup of the current data is made first, so a mistaken restore can be undone.
 * If your host has no command line, import database.sql from the zip with phpMyAdmin instead
 * and upload the proofs/ folder into storage/proofs.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/includes/bootstrap.php';

$opts = getopt('', ['file:', 'yes', 'list']);
if (isset($opts['list'])) {
    foreach (list_backups($config) as $b) {
        echo $b['name'], '  ', date('Y-m-d H:i', $b['time']), '  ', number_format($b['size'] / 1024, 1), " KB\n";
    }
    exit(0);
}
$name = (string)($opts['file'] ?? '');
$path = backup_path($config, basename($name));
if ($path === null) {
    fwrite(STDERR, "Backup not found. Use --list to see available backups.\n");
    exit(1);
}
if (!isset($opts['yes'])) {
    fwrite(STDERR, "This REPLACES all live data with {$name}. Run again with --yes to continue.\n");
    exit(1);
}

try {
    $safety = create_backup($pdo, $config);
    echo "Safety backup of current data: {$safety}\n";
    $report = restore_backup($path, $pdo, $config, storage_dir($config, 'proofs'));
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Restored {$report['tables']} tables, {$report['rows']} rows and {$report['files']} proof files.\n";
if (!$report['ok']) {
    fwrite(STDERR, "Problems found:\n - " . implode("\n - ", $report['problems']) . "\n");
    exit(1);
}
echo "All tables match the backup checksums.\n";
exit(0);
