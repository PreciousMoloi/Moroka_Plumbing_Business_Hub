<?php
defined('APP_ROOT') || exit;

$paidMonth = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date BETWEEN ? AND ?');
$paidMonth->execute([date('Y-m-01'), date('Y-m-t')]);
$stats = [
    'open_jobs' => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE status IN ('Pending', 'In Progress')")->fetchColumn(),
    'unassigned' => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE assigned_to IS NULL AND status IN ('Pending', 'In Progress')")->fetchColumn(),
    'unpaid' => (float)$pdo->query("SELECT COALESCE(SUM(balance_due), 0) FROM invoices WHERE status IN ('Issued', 'Partially Paid', 'Overdue')")->fetchColumn(),
    'overdue' => (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'Overdue'")->fetchColumn(),
    'paid_month' => (float)$paidMonth->fetchColumn(),
    'proofs' => (int)$pdo->query("SELECT COUNT(*) FROM payment_submissions WHERE status = 'Pending'")->fetchColumn(),
    'quote_requests' => (int)$pdo->query("SELECT COUNT(*) FROM quote_requests WHERE status = 'New'")->fetchColumn(),
    'portal_requests' => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE source_channel = 'Customer portal' AND status = 'Pending'")->fetchColumn(),
];
$hour = (int)date('H');
$greeting = $hour < 12 ? 'morning' : ($hour < 17 ? 'afternoon' : 'evening');
$firstName = explode(' ', current_user()['full_name'])[0];
$recentJobs = $pdo->query('SELECT j.*, c.customer_name, u.full_name AS plumber_name FROM jobs j
    JOIN customers c ON c.customer_id = j.customer_id LEFT JOIN users u ON u.user_id = j.assigned_to
    ORDER BY j.created_at DESC, j.job_id DESC LIMIT 6')->fetchAll();
$attention = $pdo->query("SELECT i.*, c.customer_name FROM invoices i JOIN customers c ON c.customer_id = i.customer_id
    WHERE i.status IN ('Issued', 'Partially Paid', 'Overdue')
    ORDER BY CASE WHEN i.status = 'Overdue' THEN 0 ELSE 1 END, i.due_date IS NULL, i.due_date ASC LIMIT 6")->fetchAll();
?>
<section class="welcome">
  <div>
    <span class="eyebrow">Overview</span>
    <h2>Good <?= $greeting ?>, <?= e($firstName) ?>.</h2>
    <p>Here is what is happening across Moroka Plumbing today.</p>
  </div>
  <div class="actions-row">
    <a class="btn secondary" href="index.php?page=invoice_new"><?= icon('receipt') ?>New invoice</a>
    <a class="btn accent" href="index.php?page=job_new"><?= icon('plus') ?>Create a job</a>
  </div>
</section>

<?php if ($stats['proofs'] || $stats['unassigned'] || $stats['portal_requests'] || $stats['quote_requests']): ?>
<div class="alert info">
  <?= icon('bell') ?>
  <span>
    <?php if ($stats['proofs']): ?><a href="index.php?page=payments"><b><?= $stats['proofs'] ?> proof(s) of payment</b> waiting for verification</a>. <?php endif; ?>
    <?php if ($stats['quote_requests']): ?><a href="index.php?page=quote_requests"><b><?= $stats['quote_requests'] ?> quotation request(s)</b> from customers</a>. <?php endif; ?>
    <?php if ($stats['portal_requests']): ?><a href="index.php?page=jobs&amp;status=open"><b><?= $stats['portal_requests'] ?> new online request(s)</b></a>. <?php endif; ?>
    <?php if ($stats['unassigned']): ?><a href="index.php?page=jobs&amp;status=unassigned"><b><?= $stats['unassigned'] ?> job(s)</b> without a plumber</a>.<?php endif; ?>
  </span>
</div>
<?php endif; ?>

<div class="stats-grid">
  <a class="stat-card" href="index.php?page=jobs&amp;status=open"><span class="stat-icon"><?= icon('wrench', 'lg') ?></span><span>Open jobs</span><strong><?= number_format($stats['open_jobs']) ?></strong><small><?= $stats['unassigned'] ?> unassigned</small></a>
  <a class="stat-card copper" href="index.php?page=invoices"><span class="stat-icon"><?= icon('receipt', 'lg') ?></span><span>Outstanding balances</span><strong><?= money($stats['unpaid']) ?></strong><small><?= $stats['overdue'] ?> overdue invoice(s)</small></a>
  <a class="stat-card good" href="index.php?page=payments"><span class="stat-icon"><?= icon('wallet', 'lg') ?></span><span>Payments this month</span><strong><?= money($stats['paid_month']) ?></strong><small>Recorded receipts</small></a>
  <a class="stat-card" href="index.php?page=payments"><span class="stat-icon"><?= icon('upload', 'lg') ?></span><span>Proofs to verify</span><strong><?= number_format($stats['proofs']) ?></strong><small>Sent by customers online</small></a>
</div>

<div class="two-col">
  <section class="panel">
    <div class="panel-head"><div><h3><?= icon('wrench') ?>Recent jobs</h3><p>Latest work recorded in the system</p></div><a href="index.php?page=jobs">View all <?= icon('arrow-right') ?></a></div>
    <?php if (!$recentJobs): ?>
      <div class="empty"><?= icon('wrench') ?>No jobs yet. Create the first job to start tracking work.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($recentJobs as $r): ?>
        <div class="list-row">
          <div>
            <a href="index.php?page=job_view&amp;id=<?= (int)$r['job_id'] ?>"><b><?= e($r['job_reference']) ?> · <?= e($r['customer_name']) ?></b></a>
            <small><?= e(mb_strimwidth($r['service_type'] ?: $r['description'], 0, 60, '…')) ?></small>
            <small><?= icon('user') ?> <?= $r['plumber_name'] ? e($r['plumber_name']) : '<span class="badge warn">Unassigned</span>' ?></small>
          </div>
          <div class="right"><?= status_badge($r['status']) ?><?= urgency_badge($r['urgency']) ?></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="panel">
    <div class="panel-head"><div><h3><?= icon('alert') ?>Invoices needing attention</h3><p>Overdue first, then by due date</p></div><a href="index.php?page=invoices">View all <?= icon('arrow-right') ?></a></div>
    <?php if (!$attention): ?>
      <div class="empty"><?= icon('check-circle') ?>No outstanding invoices.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($attention as $r): ?>
        <div class="list-row">
          <div><b><?= e($r['invoice_number']) ?></b><small><?= e($r['customer_name']) ?> · Due <?= e($r['due_date'] ?: 'upon receipt') ?></small></div>
          <div class="right"><b><?= money($r['balance_due']) ?></b><?= status_badge($r['status']) ?></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<section class="panel mt">
  <h3><?= icon('zap') ?>Quick actions</h3>
  <div class="quick-actions">
    <a href="index.php?page=customer_new"><span class="q-icon"><?= icon('user-plus') ?></span><span><b>Add customer</b><small>Create a customer record</small></span></a>
    <a href="index.php?page=job_new"><span class="q-icon"><?= icon('wrench') ?></span><span><b>Record a job</b><small>Assigned to a plumber automatically</small></span></a>
    <a href="index.php?page=quote_new"><span class="q-icon"><?= icon('file-text') ?></span><span><b>New quotation</b><small>Generate a branded quote</small></span></a>
    <a href="index.php?page=invoice_new"><span class="q-icon"><?= icon('receipt') ?></span><span><b>New invoice</b><small>Create a customer invoice</small></span></a>
  </div>
</section>
