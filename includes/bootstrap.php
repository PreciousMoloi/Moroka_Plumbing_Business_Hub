<?php
declare(strict_types=1);

// Every entry point (index.php, cron.php, bin/*.php) defines APP_ROOT before loading this file.
// Files in includes/ and pages/ refuse to run on their own.
defined('APP_ROOT') || exit;

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/portal.php';

$configFile = getenv('MOROKA_CONFIG') ?: APP_ROOT . '/config.php';
if (!is_file($configFile)) {
    fatal('Setup required. Copy config.php.example to config.php and enter your database details.', 503);
}
$config = app_config(require $configFile);
date_default_timezone_set($config['timezone']);

if (PHP_SAPI !== 'cli') {
    ob_start(); // lets json_out() discard any stray output so the chat always receives clean JSON
    send_security_headers();
    if (!defined('APP_NO_SESSION')) {
        start_secure_session();
    }
}

try {
    $pdo = db_connect($config);
} catch (Throwable $e) {
    error_log('Moroka DB connection failed: ' . $e->getMessage());
    fatal('Database connection failed. Check config.php and database setup.', 500);
}

/** Stops with a message: an HTTP error page on the web, a non-zero exit code on the command line. */
function fatal(string $message, int $httpStatus): never
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    http_response_code($httpStatus);
    exit($message);
}
