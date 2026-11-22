<?php
declare(strict_types=1);

// This app needs PHP 8.1 or newer. Checked here, before any newer syntax is loaded,
// so an old PHP shows a clear message instead of a parse error.
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Moroka Plumbing Business Hub needs PHP 8.1 or newer. This server is running PHP ' . PHP_VERSION
        . '. In WampServer: left-click the tray icon > PHP > Version, and pick 8.1 or higher.');
}

/*
 * Scheduled backup + restore test.
 *
 * From a server cron job:   php /path/to/cron.php            (add --force to back up even if not due)
 * From a free web cron service (e.g. cron-job.org) calling once an hour:
 *     https://your-site/cron.php?key=YOUR_CRON_KEY
 * The key must be set in config.php (cron_key, at least 32 characters). Without it, web calls get 404.
 * A backup is only made when the last one is older than backup_interval_hours.
 */

define('APP_ROOT', __DIR__);
define('APP_NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    $key = (string)$config['cron_key'];
    $given = $_SERVER['HTTP_X_CRON_KEY'] ?? ($_GET['key'] ?? '');
    if (strlen($key) < 32 || !is_string($given) || !hash_equals($key, $given)) {
        http_response_code(404);
        exit('Not found');
    }
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
}

$force = $isCli && in_array('--force', $argv ?? [], true);
$messages = run_scheduled_jobs($pdo, $config, $force);
echo implode("\n", $messages), "\n";

$failed = (bool)array_filter($messages, fn($m) => str_contains($m, 'FAILED'));
if ($failed && !$isCli) {
    http_response_code(500);
}
exit($failed ? 1 : 0);
