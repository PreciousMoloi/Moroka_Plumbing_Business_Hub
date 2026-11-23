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
 * Moroka Plumbing Business Hub - front controller.
 * Every page is index.php?page=NAME. Public pages (login, register, setup, forgot, reset) work
 * without logging in; everything else requires a signed-in, active account with the right role.
 */

define('APP_ROOT', __DIR__);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

verify_csrf();

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'dashboard';
$error = null;

// ----------------------------------------------------------------------------- log out (POST only)
if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && current_user()) {
        log_action($pdo, 'User logged out', 'user', (int)current_user()['user_id']);
        sign_out();
        flash('You have been logged out.');
        redirect('index.php?page=login');
    }
    redirect('index.php');
}

// ----------------------------------------------------------------------------- public pages
$publicPages = [
    'login' => 'Welcome back',
    'register' => 'Create your account',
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
    if (in_array($page, ['login', 'register', 'setup', 'forgot'], true) && current_user()) {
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
    if (role() === 'plumber') {
        require_role(OFFICE_ROLES);
    }
    if (role() === 'customer') {
        // Customers may only open their own quotations and invoices.
        $own = $pdo->prepare('SELECT COUNT(*) FROM ' . ($type === 'quotation' ? 'quotations WHERE quotation_id' : 'invoices WHERE invoice_id')
            . " = ? AND customer_id = ? AND status <> 'Draft'");
        $own->execute([$id, my_customer_id()]);
        if ((int)$own->fetchColumn() === 0) {
            http_response_code(404);
            exit('Document not found.');
        }
    }
    $html = document_html($pdo, $type, $id);
    if ($html === '') {
        http_response_code(404);
        exit('Document not found.');
    }
    require __DIR__ . '/pages/print.php';
    exit;
}
if ($page === 'proof') {
    require_role(OFFICE_ROLES);
    $s = $pdo->prepare('SELECT proof_file, proof_name FROM payments WHERE payment_id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    send_proof($config, $s->fetch() ?: []);
}
if ($page === 'submission_proof') {
    require_role(['owner', 'admin', 'customer']);
    $sql = 'SELECT proof_file, proof_name FROM payment_submissions WHERE submission_id = ?';
    $params = [(int)($_GET['id'] ?? 0)];
    if (role() === 'customer') {
        $sql .= ' AND customer_id = ?';
        $params[] = my_customer_id();
    }
    $s = $pdo->prepare($sql);
    $s->execute($params);
    send_proof($config, $s->fetch() ?: []);
}
if ($page === 'messages') {
    // JSON feed for the job chat: new messages after ?after=ID.
    $job = accessible_job($pdo, (int)($_GET['job'] ?? 0));
    if (!$job) {
        json_out(['ok' => false, 'reload' => true, 'user' => (int)current_user()['user_id'],
            'error' => 'This chat is not available to the account that is logged in now. Refresh the page.'], 404);
    }
    $messages = job_messages($pdo, (int)$job['job_id'], max(0, (int)($_GET['after'] ?? 0)));
    // Only count messages as read when the chat is actually on screen (seen=1), not in a background tab.
    if (($_GET['seen'] ?? '') === '1') {
        mark_messages_read($pdo, (int)$job['job_id']);
    }
    json_out(['ok' => true, 'user' => (int)current_user()['user_id'], 'status' => $job['status'], 'messages' => $messages]);
}
if ($page === 'unread') {
    // JSON: unread chat messages for the logged-in user, so menus and dashboards update without reloading.
    json_out(['ok' => true, 'total' => total_unread($pdo)]);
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

// page => [title, roles allowed, file in pages/]
$office = OFFICE_ROLES;
$pages = [
    'dashboard' => ['Dashboard', ALL_ROLES, match (role()) {
        'customer' => 'dashboard_customer', 'plumber' => 'dashboard_plumber', default => 'dashboard'}],
    'customers' => ['Customers', $office, 'customers'],
    'customer_new' => ['Add customer', $office, 'customer_form'],
    'customer_edit' => ['Edit customer', $office, 'customer_form'],
    'jobs' => [role() === 'plumber' ? 'My jobs' : 'Jobs', STAFF_ROLES, 'jobs'],
    'job_new' => ['Create job', $office, 'job_form'],
    'job_edit' => ['Edit job', $office, 'job_form'],
    'job_view' => ['Job details', ALL_ROLES, 'job_view'],
    'quotations' => ['Quotations', $office, 'quotations'],
    'quote_new' => ['New quotation', $office, 'document_form'],
    'invoices' => ['Invoices', $office, 'invoices'],
    'invoice_new' => ['New invoice', $office, 'document_form'],
    'payments' => ['Payments', $office, 'payments'],
    'documents' => ['Document archive', $office, 'documents'],
    'requests' => ['My service requests', ['customer'], 'requests'],
    'request_new' => ['Request a plumber', ['customer'], 'request_new'],
    'quote_request' => ['Request a quotation', ['customer'], 'quote_request'],
    'quote_requests' => ['Quotation requests', $office, 'quote_requests'],
    'billing' => ['Invoices & payments', ['customer'], 'billing'],
    'pay' => ['Send proof of payment', ['customer'], 'pay'],
    'account' => ['My account', ALL_ROLES, 'account'],
    'users' => ['Team accounts', ['owner'], 'users'],
    'settings' => ['Business settings', ['owner'], 'settings'],
    'backup' => ['Data backups', ['owner'], 'backup'],
];

if (!isset($pages[$page])) {
    http_response_code(404);
    page_header('Page not found', $page);
    echo '<section class="panel empty-state">' . icon('search') . '<h3>Page not found</h3><a class="btn secondary" href="index.php">Back to dashboard</a></section>';
    page_footer();
    exit;
}
[$title, $allowed, $file] = $pages[$page];
require_role($allowed);

page_header($title, $page);
require __DIR__ . '/pages/' . $file . '.php';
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
