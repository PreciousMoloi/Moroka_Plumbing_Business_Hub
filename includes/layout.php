<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/** An icon from assets/icons.svg. Decorative unless a label is given. */
function icon(string $name, string $class = '', string $label = ''): string
{
    $aria = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="' . e($label) . '"';
    return '<svg class="icon ' . e($class) . '" ' . $aria . ' focusable="false"><use href="assets/icons.svg#' . e($name) . '"></use></svg>';
}

/** The brand mark: a water drop with a wrench, drawn inline so it can use a gradient. */
function brand_mark(string $size = ''): string
{
    $id = 'g' . bin2hex(random_bytes(3));
    return '<span class="brand-mark ' . e($size) . '" aria-hidden="true"><svg viewBox="0 0 48 48">'
        . '<defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3aa6e0"/>'
        . '<stop offset="1" stop-color="#1d4fa0"/></linearGradient></defs>'
        . '<path d="M24 4s14 15 14 25.5a14 14 0 0 1-28 0C10 19 24 4 24 4z" fill="url(#' . $id . ')"/>'
        . '<path d="M28.6 22.6a4.2 4.2 0 0 0-5.5 5.5l-6 6a1.6 1.6 0 0 0 2.3 2.3l6-6a4.2 4.2 0 0 0 5.5-5.5l-2.4 2.4-2.2-.6-.6-2.2z" fill="#fff"/>'
        . '<path d="M17 21c.8-3.2 2.8-6.5 5-9" stroke="#fff" stroke-opacity=".55" stroke-width="2" stroke-linecap="round" fill="none"/>'
        . '</svg></span>';
}

function status_badge(string $status): string
{
    $icon = match ($status) {
        'Paid', 'Completed', 'Accepted', 'Approved', 'Active' => 'check-circle',
        'Overdue', 'Rejected', 'Cancelled', 'Inactive' => 'alert',
        'Awaiting verification', 'Pending', 'With our office' => 'clock',
        'Quotation ready' => 'check-circle',
        'Declined' => 'alert',
        'In Progress' => 'wrench',
        default => '',
    };
    $class = match ($status) {
        'Awaiting verification', 'With our office' => 'info',
        'Quotation ready' => 'good',
        'Declined' => 'bad',
        'Approved', 'Active' => 'good',
        'Inactive' => 'bad',
        default => badge_class($status),
    };
    return '<span class="badge ' . $class . '">' . ($icon ? icon($icon) : '') . e($status) . '</span>';
}

function urgency_badge(string $urgency): string
{
    return match ($urgency) {
        'Emergency' => '<span class="badge bad pulse">' . icon('zap') . 'Emergency</span>',
        'Urgent' => '<span class="badge warn">' . icon('zap') . 'Urgent</span>',
        default => '',
    };
}

/** Counts shown as small badges in the menu. */
function nav_counts(PDO $pdo): array
{
    $c = [];
    if (is_office()) {
        $c['payments'] = (int)$pdo->query("SELECT COUNT(*) FROM payment_submissions WHERE status = 'Pending'")->fetchColumn();
        $c['quote_requests'] = (int)$pdo->query("SELECT COUNT(*) FROM quote_requests WHERE status = 'New'")->fetchColumn();
        $c['jobs'] = (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE assigned_to IS NULL AND status IN ('Pending', 'In Progress')")->fetchColumn();
    } elseif (role() === 'plumber') {
        $s = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE assigned_to = ? AND status IN ('Pending', 'In Progress')");
        $s->execute([current_user()['user_id']]);
        $c['jobs'] = (int)$s->fetchColumn();
    } elseif (role() === 'customer') {
        $s = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE customer_id = ? AND balance_due > 0 AND status IN ('Issued', 'Partially Paid', 'Overdue')");
        $s->execute([my_customer_id()]);
        $c['billing'] = (int)$s->fetchColumn();
        $s = $pdo->prepare('SELECT job_id FROM jobs WHERE customer_id = ?');
        $s->execute([my_customer_id()]);
        $c['requests'] = total_unread($pdo);
    }
    return $c;
}

/** Menu entries per role: [page, icon, label, pages that highlight it]. Null = section heading. */
function nav_items(): array
{
    return match (role()) {
        'customer' => [
            ['dashboard', 'home', 'Home', []],
            ['request_new', 'plus', 'Request a plumber', []],
            ['quote_request', 'file-text', 'Request a quotation', []],
            ['requests', 'message', 'My requests', ['job_view']],
            ['billing', 'receipt', 'Invoices & payments', ['pay']],
            ['account', 'user', 'My account', []],
        ],
        'plumber' => [
            ['dashboard', 'dashboard', 'Today', []],
            ['jobs', 'wrench', 'My jobs', ['job_view']],
            ['account', 'user', 'My account', []],
        ],
        default => array_merge([
            null, ['dashboard', 'dashboard', 'Dashboard', []],
            null, ['customers', 'users', 'Customers', ['customer_new', 'customer_edit']],
            ['jobs', 'wrench', 'Jobs', ['job_new', 'job_edit', 'job_view']],
            ['quote_requests', 'bell', 'Quotation requests', []],
            ['quotations', 'file-text', 'Quotations', ['quote_new']],
            ['invoices', 'receipt', 'Invoices', ['invoice_new']],
            ['payments', 'wallet', 'Payments', []],
            ['documents', 'archive', 'Document archive', []],
            null, ['account', 'key', 'My account', []],
        ], is_owner() ? [
            ['users', 'shield', 'Team accounts', []],
            ['settings', 'settings', 'Business settings', []],
            ['backup', 'database', 'Backups', []],
        ] : []),
    };
}

function page_header(string $title, string $current): void
{
    global $pdo;
    $user = current_user();
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0b2147">
<title><?= e($title) ?> · Moroka Plumbing</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?= $user ? 'app role-' . e($user['role']) : 'public' ?>"<?= $user ? ' data-unread-feed="index.php?page=unread"' : '' ?>>
<?php if ($user):
    $counts = nav_counts($pdo);
    $sections = ['Overview', 'Work', 'Account'];
    $section = 0;
    ?>
<a class="skip-link" href="#main">Skip to content</a>
<div class="nav-scrim" data-nav-close></div>
<aside class="sidebar" id="sidebar" aria-label="Main menu">
  <a class="brand" href="index.php"><?= brand_mark() ?><span class="brand-text"><b>MOROKA</b><small>PLUMBING</small></span></a>
  <nav>
    <?php foreach (nav_items() as $item):
        if ($item === null) {
            echo '<span class="nav-label">' . e($sections[$section++] ?? '') . '</span>';
            continue;
        }
        [$p, $ic, $label, $also] = $item;
        $active = $current === $p || in_array($current, $also, true);
        $count = $counts[$p] ?? 0;
        ?>
      <a href="index.php<?= $p === 'dashboard' ? '' : '?page=' . e($p) ?>" class="<?= $active ? 'active' : '' ?>" <?= $active ? 'aria-current="page"' : '' ?>>
        <?= icon($ic) ?><span><?= e($label) ?></span><?php if ($p === 'requests'): ?><em class="nav-count" data-unread-badge<?= $count > 0 ? '' : ' hidden' ?>><?= $count ?: '' ?></em><?php elseif ($count > 0): ?><em class="nav-count"><?= $count ?></em><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="sidebar-user">
    <span class="avatar"><?= e(mb_strtoupper(mb_substr($user['full_name'], 0, 1))) ?></span>
    <span class="who"><b><?= e($user['full_name']) ?></b><small><?= e(role_label($user['role'])) ?></small></span>
    <form method="post" action="index.php?page=logout">
      <?= csrf_field() ?>
      <button class="icon-btn" title="Log out" aria-label="Log out"><?= icon('logout') ?></button>
    </form>
  </div>
</aside>
<main class="main" id="main">
  <header class="topbar">
    <button class="icon-btn menu-toggle" type="button" data-nav-open aria-controls="sidebar" aria-label="Open menu"><?= icon('menu') ?></button>
    <div class="topbar-title">
      <span class="eyebrow"><?= e(match ($user['role']) { 'customer' => 'Customer portal', 'plumber' => 'Field team', default => 'Business operations' }) ?></span>
      <h1><?= e($title) ?></h1>
    </div>
    <div class="topbar-right">
      <span class="date-pill"><?= icon('calendar') ?><?= date('D, d M Y') ?></span>
    </div>
  </header>
  <div class="content">
<?php else: ?>
<main class="auth-shell">
  <aside class="auth-hero">
    <a class="brand" href="index.php"><?= brand_mark('lg') ?><span class="brand-text"><b>MOROKA</b><small>PLUMBING</small></span></a>
    <div class="hero-copy">
      <h2>Reliable plumbing,<br>handled from one place.</h2>
      <p>Request a plumber, chat with your technician, share your location and keep track of invoices and payments.</p>
      <ul class="hero-services">
        <?php foreach (SERVICE_TYPES as $service => $ic): if ($service === 'Other') continue; ?>
          <li><?= icon($ic) ?><?= e(['Tiling' => 'Tiling', 'Bathroom renovation' => 'Bathroom renovations'][$service] ?? $service . 's') ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <svg class="hero-wave" viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true"><path d="M0 60c100-40 200 40 300 0s200-40 300 0v60H0z"/><path d="M0 80c120-30 220 30 320 0s180-30 280 0v40H0z"/></svg>
  </aside>
  <section class="auth-main">
<?php endif;
    render_messages();
}

/** Form errors (inline), flash messages (toasts) and one-time secrets. */
function render_messages(): void
{
    global $error;
    if (!empty($error)) {
        echo '<div class="alert error" role="alert" tabindex="-1" data-autofocus>' . icon('alert') . '<span>' . e($error) . '</span></div>';
    }
    if ($f = take_flash()) {
        $type = in_array($f['type'], ['success', 'error', 'warning'], true) ? $f['type'] : 'success';
        $ic = ['success' => 'check-circle', 'error' => 'alert', 'warning' => 'info'][$type];
        echo '<div class="toast-zone"><div class="toast ' . $type . '" role="status">' . icon($ic)
            . '<span>' . e($f['message']) . '</span><button type="button" class="toast-close" aria-label="Dismiss">' . icon('x') . '</button></div></div>';
    }
    if ($s = take_show_once()) {
        echo '<div class="alert warning secret-box">' . icon('key') . '<div><b>' . e($s['title']) . '</b>'
            . '<div class="secret-row"><code class="secret">' . e($s['value']) . '</code>'
            . '<button type="button" class="btn secondary small" data-copy="' . e($s['value']) . '">' . icon('copy') . 'Copy</button></div>'
            . '<span>' . e($s['note']) . '</span></div></div>';
    }
}

function page_footer(): void
{
    if (current_user()): ?>
  </div>
  <footer class="footer">Moroka Plumbing <span>·</span> Business Hub</footer>
</main>
<?php else: ?>
  </section>
</main>
<?php endif; ?>
<script src="assets/app.js"></script>
</body>
</html>
<?php
}
