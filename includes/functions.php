<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

// ---------------------------------------------------------------------------
// Configuration and database
// ---------------------------------------------------------------------------

/** Fills in defaults so the rest of the code can rely on every key existing. */
function app_config(array $c): array
{
    $defaults = [
        'db_driver' => 'mysql',
        'db_host' => 'localhost',
        'db_name' => '',
        'db_user' => '',
        'db_pass' => '',
        'db_path' => '',            // SQLite only (used by the test suite)
        'app_url' => '',
        'timezone' => 'Africa/Johannesburg',
        'storage_path' => APP_ROOT . '/storage',
        'backup_keep' => 14,
        'backup_interval_hours' => 24,
        'backup_password' => '',
        'cron_key' => '',
        'restore_test' => [],
        'staff_email_domain' => 'moroka.co.za',
    ];
    $c = array_merge($defaults, $c);
    $c['backup_keep'] = max(1, (int)$c['backup_keep']);
    $c['backup_interval_hours'] = max(1, (int)$c['backup_interval_hours']);
    $c['storage_path'] = rtrim((string)$c['storage_path'], '/\\');
    return $c;
}

/** Opens a PDO connection from a config array (also used for the restore-test database). */
function db_connect(array $c): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if (($c['db_driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['db_path'], null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        return $pdo;
    }
    $options[PDO::ATTR_EMULATE_PREPARES] = false;
    $dsn = 'mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4';
    return new PDO($dsn, (string)$c['db_user'], (string)$c['db_pass'], $options);
}

// ---------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------

function e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function money(mixed $v): string
{
    return 'R ' . number_format((float)$v, 2, '.', ',');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/** True for background requests from the chat (fetch with Accept: application/json). */
function wants_json(): bool
{
    return str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

function json_out(array $data, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

function today(): string
{
    return date('Y-m-d');
}

function db_driver(PDO $pdo): string
{
    return (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
}

/** A one-off message shown on the next page (after a redirect). */
function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** A secret (recovery code or reset link) shown exactly once on the next page. */
function show_once(string $title, string $value, string $note): void
{
    $_SESSION['show_once'] = ['title' => $title, 'value' => $value, 'note' => $note];
}

function take_show_once(): ?array
{
    $s = $_SESSION['show_once'] ?? null;
    unset($_SESSION['show_once']);
    return $s;
}

/** Re-fills a form field with what the user typed when the form is shown again after an error. */
function old(string $key, mixed $default = ''): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST[$key]) && is_string($_POST[$key])) {
        return $_POST[$key];
    }
    return (string)($default ?? '');
}

function selected(mixed $a, mixed $b): string
{
    return (string)$a === (string)$b ? 'selected' : '';
}

// ---------------------------------------------------------------------------
// Users, roles and audit log
// ---------------------------------------------------------------------------

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_owner(): bool
{
    return (current_user()['role'] ?? '') === 'owner';
}

function log_action(PDO $pdo, string $action, ?string $type = null, ?int $id = null, ?string $details = null): void
{
    $s = $pdo->prepare('INSERT INTO audit_logs(user_id, action, entity_type, entity_id, details) VALUES (?,?,?,?,?)');
    $s->execute([current_user()['user_id'] ?? null, $action, $type, $id, $details]);
}

// ---------------------------------------------------------------------------
// Business data helpers
// ---------------------------------------------------------------------------

function settings(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM business_settings WHERE setting_id = 1')->fetch() ?: [];
}

/**
 * Returns the next reference number, e.g. MP-2026-0007.
 * Uses a counter row that is locked by the UPDATE, so two people saving at the same
 * moment can never get the same number. Call it inside a transaction.
 * The first time a prefix/year is used, the counter starts from the highest existing number.
 */
function next_ref(PDO $pdo, string $table, string $column, string $prefix): string
{
    $allowed = ['jobs' => 'job_reference', 'quotations' => 'quotation_number', 'invoices' => 'invoice_number'];
    if (($allowed[$table] ?? null) !== $column) {
        throw new LogicException('Unknown reference column.');
    }
    $base = $prefix . '-' . date('Y') . '-';
    $key = $table . ':' . $base;

    // Prefixes are validated to contain only A-Z, 0-9 and '-', so no LIKE wildcards can appear in $base.
    $existing = $pdo->prepare("SELECT {$column} FROM {$table} WHERE {$column} LIKE ?");
    $existing->execute([$base . '%']);
    $max = 0;
    foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $ref) {
        $suffix = substr((string)$ref, strlen($base));
        if (ctype_digit($suffix)) {
            $max = max($max, (int)$suffix);
        }
    }
    $ignore = db_driver($pdo) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $pdo->prepare("{$ignore} INTO ref_counters(counter_key, counter_value) VALUES (?, ?)")->execute([$key, $max]);
    $pdo->prepare('UPDATE ref_counters SET counter_value = counter_value + 1 WHERE counter_key = ?')->execute([$key]);
    $s = $pdo->prepare('SELECT counter_value FROM ref_counters WHERE counter_key = ?');
    $s->execute([$key]);
    $next = (int)$s->fetchColumn();
    if ($next <= $max) {
        // Counter fell behind the saved records (for example after restoring a backup): catch up.
        $next = $max + 1;
        $pdo->prepare('UPDATE ref_counters SET counter_value = ? WHERE counter_key = ?')->execute([$next, $key]);
    }
    return $base . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

/** Converts a money amount to whole cents so comparisons are exact. */
function to_cents(mixed $amount): int
{
    return (int)round((float)$amount * 100);
}

/** Works out amount paid, balance and status for one invoice from its payments. */
function refresh_invoice_status(PDO $pdo, int $id): void
{
    $s = $pdo->prepare('SELECT total, due_date, status FROM invoices WHERE invoice_id = ?');
    $s->execute([$id]);
    $inv = $s->fetch();
    if (!$inv || $inv['status'] === 'Cancelled') {
        return;
    }
    $p = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?');
    $p->execute([$id]);
    $paidCents = to_cents($p->fetchColumn());
    $balanceCents = max(0, to_cents($inv['total']) - $paidCents);

    if ($balanceCents === 0) {
        $status = 'Paid';
    } elseif (!empty($inv['due_date']) && $inv['due_date'] < today()) {
        $status = 'Overdue';
    } elseif ($paidCents > 0) {
        $status = 'Partially Paid';
    } else {
        $status = 'Issued';
    }
    $u = $pdo->prepare('UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE invoice_id = ?');
    $u->execute([number_format($paidCents / 100, 2, '.', ''), number_format($balanceCents / 100, 2, '.', ''), $status, $id]);
}

/** Marks unpaid invoices whose due date has passed as Overdue. Runs on every signed-in page load. */
function refresh_overdue_invoices(PDO $pdo): void
{
    $s = $pdo->prepare("UPDATE invoices SET status = 'Overdue'
        WHERE status IN ('Issued', 'Partially Paid') AND due_date IS NOT NULL AND due_date < ? AND balance_due > 0");
    $s->execute([today()]);
}

function badge_class(string $status): string
{
    return match ($status) {
        'Completed', 'Paid', 'Accepted' => 'good',
        'In Progress', 'Partially Paid', 'Sent' => 'info',
        'Cancelled', 'Rejected', 'Overdue' => 'bad',
        'Pending', 'Draft' => 'warn',
        default => 'neutral',
    };
}

/** Small key/value store for backup and restore-test status. */
function status_get(PDO $pdo, string $name): ?array
{
    $s = $pdo->prepare('SELECT value, updated_at FROM system_status WHERE name = ?');
    $s->execute([$name]);
    $row = $s->fetch();
    return $row ?: null;
}

function status_set(PDO $pdo, string $name, string $value): void
{
    $pdo->prepare('DELETE FROM system_status WHERE name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO system_status(name, value, updated_at) VALUES (?,?,?)')->execute([$name, $value, time()]);
}

/** Builds an absolute URL to this app, for reset links. */
function app_url(array $config, string $path): string
{
    $base = rtrim((string)$config['app_url'], '/');
    if ($base === '') {
        $scheme = is_https() ? 'https' : 'http';
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
        $base = $scheme . '://' . $host . $dir;
    }
    return $base . '/' . ltrim($path, '/');
}

/** Renders a printable quotation or invoice. */
function document_html(PDO $pdo, string $type, int $id): string
{
    $isQ = $type === 'quotation';
    $table = $isQ ? 'quotations' : 'invoices';
    $key = $isQ ? 'quotation_id' : 'invoice_id';
    $itemsTable = $isQ ? 'quotation_items' : 'invoice_items';

    $q = $pdo->prepare("SELECT d.*, c.customer_name, c.phone, c.email, c.address AS customer_address,
            j.job_reference, j.job_address, j.description AS job_description
        FROM {$table} d
        JOIN customers c ON c.customer_id = d.customer_id
        LEFT JOIN jobs j ON j.job_id = d.job_id
        WHERE d.{$key} = ?");
    $q->execute([$id]);
    $d = $q->fetch();
    if (!$d) {
        return '';
    }
    $it = $pdo->prepare("SELECT * FROM {$itemsTable} WHERE {$key} = ? ORDER BY item_id");
    $it->execute([$id]);
    $items = $it->fetchAll();
    $s = settings($pdo);

    ob_start();
    require APP_ROOT . '/pages/document.php';
    return (string)ob_get_clean();
}
