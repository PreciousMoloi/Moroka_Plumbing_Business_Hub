<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

function nav_link(string $page, string $current, string $icon, string $label): string
{
    $groups = [
        'customers' => ['customers', 'customer_new', 'customer_edit'],
        'jobs' => ['jobs', 'job_new', 'job_edit'],
        'quotations' => ['quotations', 'quote_new'],
        'invoices' => ['invoices', 'invoice_new'],
        'users' => ['users'],
    ];
    $active = in_array($current, $groups[$page] ?? [$page], true) ? 'active' : '';
    $href = $page === 'dashboard' ? 'index.php' : 'index.php?page=' . $page;
    return '<a href="' . e($href) . '" class="' . $active . '">' . $icon . ' <span>' . e($label) . '</span></a>';
}

function page_header(string $title, string $current): void
{
    $user = current_user();
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Moroka Plumbing</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<?php if ($user): ?>
<aside class="sidebar">
  <a class="brand" href="index.php"><span class="brand-mark">MP</span><span><b>MOROKA</b><small>PLUMBING</small></span></a>
  <nav>
    <?= nav_link('dashboard', $current, '▦', 'Dashboard') ?>
    <?= nav_link('customers', $current, '♙', 'Customers') ?>
    <?= nav_link('jobs', $current, '⚒', 'Jobs') ?>
    <?= nav_link('quotations', $current, '▤', 'Quotations') ?>
    <?= nav_link('invoices', $current, '▣', 'Invoices') ?>
    <?= nav_link('payments', $current, 'R', 'Payments') ?>
    <?= nav_link('documents', $current, '▧', 'Document archive') ?>
    <?= nav_link('account', $current, '⚿', 'My account') ?>
    <?php if ($user['role'] === 'owner'): ?>
      <?= nav_link('users', $current, '♧', 'Team accounts') ?>
      <?= nav_link('settings', $current, '⚙', 'Business settings') ?>
      <?= nav_link('backup', $current, '⇩', 'Backups') ?>
    <?php endif; ?>
  </nav>
  <div class="sidebar-bottom">
    <span class="avatar"><?= e(mb_strtoupper(mb_substr($user['full_name'], 0, 1))) ?></span>
    <span><b><?= e($user['full_name']) ?></b><small><?= e(ucfirst($user['role'])) ?></small></span>
    <form method="post" action="index.php?page=logout" class="logout-form">
      <?= csrf_field() ?>
      <button class="logout" title="Sign out" aria-label="Sign out">↗</button>
    </form>
  </div>
</aside>
<main class="main">
  <header class="topbar">
    <div><span class="eyebrow">BUSINESS OPERATIONS</span><h1><?= e($title) ?></h1></div>
    <span class="date-pill">◷ <?= date('D, d M Y') ?></span>
  </header>
  <div class="content">
<?php else: ?>
<main class="auth-shell">
<?php endif;
    render_messages();
}

/** Flash messages, form errors and one-time secrets. */
function render_messages(): void
{
    global $error;
    if (!empty($error)) {
        echo '<div class="alert error">' . e($error) . '</div>';
    }
    if ($f = take_flash()) {
        $type = in_array($f['type'], ['success', 'error', 'warning'], true) ? $f['type'] : 'success';
        echo '<div class="alert ' . $type . '">' . e($f['message']) . '</div>';
    }
    if ($s = take_show_once()) {
        echo '<div class="alert warning secret-box"><b>' . e($s['title']) . '</b>'
            . '<code class="secret">' . e($s['value']) . '</code>'
            . '<span>' . e($s['note']) . '</span></div>';
    }
}

function page_footer(): void
{
    if (current_user()): ?>
  </div>
  <footer class="footer">Moroka Plumbing Business Hub <span>·</span> Internal business system</footer>
</main>
<?php else: ?>
</main>
<?php endif; ?>
<script src="assets/app.js"></script>
</body>
</html>
<?php
}
