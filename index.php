<?php
declare(strict_types=1);

/*
 * Moroka Plumbing Business Hub - front controller.
 * Every page is index.php?page=NAME. Public pages (login, setup, forgot, reset) work without
 * signing in; everything else requires a signed-in, active account.
 */

define('APP_ROOT', __DIR__);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

verify_csrf();

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'dashboard';
$error = null;

// ----------------------------------------------------------------------------- sign out (POST only)
if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && current_user()) {
        log_action($pdo, 'User logged out', 'user', (int)current_user()['user_id']);
        sign_out();
        flash('You have been signed out.');
        redirect('index.php?page=login');
    }
    redirect('index.php');
}

// ----------------------------------------------------------------------------- public pages
$publicPages = [
    'login' => 'Welcome back',
    'setup' => 'Initial setup',
    'forgot' => 'Reset your password',
    'reset' => 'Choose a new password',
];
if (isset($publicPages[$page])) {
    $hasUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
    if ($page === 'setup' && $hasUsers) {
        redirect('index.php?page=login');
    }
    if ($page === 'login' && !$hasUsers) {
        redirect('index.php?page=setup');
    }
    if (in_array($page, ['login', 'setup', 'forgot'], true) && current_user()) {
        redirect('index.php');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require __DIR__ . '/includes/auth_actions.php';
    }
    page_header($publicPages[$page], $page);
    require __DIR__ . '/pages/' . $page . '.php';
    page_footer();
    exit;
}

// ----------------------------------------------------------------------------- signed-in area
require_login($pdo);
refresh_overdue_invoices($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/includes/actions.php';
}

// Pages that send something other than a normal HTML page.
if ($page === 'print') {
    $type = ($_GET['type'] ?? '') === 'quotation' ? 'quotation' : 'invoice';
    $id = (int)($_GET['id'] ?? 0);
    $html = document_html($pdo, $type, $id);
    if ($html === '') {
        http_response_code(404);
        exit('Document not found.');
    }
    require __DIR__ . '/pages/print.php';
    exit;
}
if ($page === 'proof') {
    $s = $pdo->prepare('SELECT proof_file, proof_name FROM payments WHERE payment_id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    send_proof($config, $s->fetch() ?: []);
}
if ($page === 'backup_download') {
    require_owner();
    $name = is_string($_GET['file'] ?? null) ? $_GET['file'] : '';
    $path = backup_path($config, $name);
    if ($path === null) {
        http_response_code(404);
        exit('Backup not found.');
    }
    log_action($pdo, 'Backup downloaded', 'backup', null, $name);
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    readfile($path);
    exit;
}

$pages = [
    'dashboard' => 'Dashboard',
    'customers' => 'Customers',
    'customer_new' => 'Add customer',
    'customer_edit' => 'Edit customer',
    'jobs' => 'Jobs',
    'job_new' => 'Create job',
    'job_edit' => 'Edit job',
    'quotations' => 'Quotations',
    'quote_new' => 'New quotation',
    'invoices' => 'Invoices',
    'invoice_new' => 'New invoice',
    'payments' => 'Payments',
    'documents' => 'Document archive',
    'account' => 'My account',
    'users' => 'Team accounts',
    'settings' => 'Business settings',
    'backup' => 'Data backups',
];
$ownerPages = ['users', 'settings', 'backup'];
$files = [
    'customer_new' => 'customer_form', 'customer_edit' => 'customer_form',
    'job_new' => 'job_form', 'job_edit' => 'job_form',
    'quote_new' => 'document_form', 'invoice_new' => 'document_form',
];

if (!isset($pages[$page])) {
    http_response_code(404);
    page_header('Page not found', $page);
    echo '<section class="panel"><h3>Page not found</h3><a href="index.php">Return to dashboard</a></section>';
    page_footer();
    exit;
}
if (in_array($page, $ownerPages, true)) {
    require_owner();
}

page_header($pages[$page], $page);
require __DIR__ . '/pages/' . ($files[$page] ?? $page) . '.php';
page_footer();

// Automatic daily backup: if one is due, run it after the page has been sent.
if (backup_due($pdo, $config)) {
    session_write_close();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    try {
        run_scheduled_jobs($pdo, $config);
    } catch (Throwable $e) {
        error_log('Moroka scheduled backup error: ' . $e);
    }
}
