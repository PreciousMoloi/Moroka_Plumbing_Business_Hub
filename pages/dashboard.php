<?php
defined('APP_ROOT') || exit;

$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$paidMonth = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date BETWEEN ? AND ?');
$paidMonth->execute([$monthStart, $monthEnd]);
$stats = [
    'customers' => (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
    'open_jobs' => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE status IN ('Pending', 'In Progress')")->fetchColumn(),
    'unpaid' => (float)$pdo->query("SELECT COALESCE(SUM(balance_due), 0) FROM invoices WHERE status IN ('Issued', 'Partially Paid', 'Overdue')")->fetchColumn(),
    'overdue' => (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'Overdue'")->fetchColumn(),
    'paid_month' => (float)$paidMonth->fetchColumn(),
];
$hour = (int)date('H');
$greeting = $hour < 12 ? 'morning' : ($hour < 17 ? 'afternoon' : 'evening');
$firstName = explode(' ', current_user()['full_name'])[0];
$recentJobs = $pdo->query('SELECT j.*, c.customer_name FROM jobs j JOIN customers c ON c.customer_id = j.customer_id
    ORDER BY j.created_at DESC, j.job_id DESC LIMIT 6')->fetchAll();
$attention = $pdo->query("SELECT i.*, c.customer_name FROM invoices i JOIN customers c ON c.customer_id = i.customer_id
    WHERE i.status IN ('Issued', 'Partially Paid', 'Overdue')
    ORDER BY CASE WHEN i.status = 'Overdue' THEN 0 ELSE 1 END, i.due_date IS NULL, i.due_date ASC LIMIT 6")->fetchAll();
?>
<section class="welcome">
  <div>
    <span class="eyebrow">OVERVIEW</span>
    <h2>Good <?= $greeting ?>, <?= e($firstName) ?>.</h2>
    <p>Here is what is happening across Moroka Plumbing today.</p>
  </div>
  <a class="btn primary" href="index.php?page=job_new">＋ Create a job</a>
</section>

<div class="stats-grid">
  <div class="stat-card"><span>Total customers</span><strong><?= number_format($stats['customers']) ?></strong><small>Registered customer records</small></div>
  <div class="stat-card"><span>Open jobs</span><strong><?= number_format($stats['open_jobs']) ?></strong><small>Pending or in progress</small></div>
  <div class="stat-card"><span>Outstanding balances</span><strong><?= money($stats['unpaid']) ?></strong><small><?= $stats['overdue'] ?> overdue invoice(s)</small></div>
  <div class="stat-card"><span>Payments this month</span><strong><?= money($stats['paid_month']) ?></strong><small>Recorded receipts</small></div>
</div>

<div class="two-col">
  <section class="panel">
    <div class="panel-head"><div><h3>Recent jobs</h3><p>Latest work recorded in the system</p></div><a href="index.php?page=jobs">View all →</a></div>
    <?php if (!$recentJobs): ?>
      <div class="empty">No jobs yet. Create the first job to start tracking work.</div>
    <?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th>Reference</th><th>Customer</th><th>Job</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($recentJobs as $r): ?>
          <tr>
            <td><a href="index.php?page=job_edit&amp;id=<?= (int)$r['job_id'] ?>"><b><?= e($r['job_reference']) ?></b></a></td>
            <td><?= e($r['customer_name']) ?></td>
            <td><?= e(mb_strimwidth($r['description'], 0, 42, '…')) ?></td>
            <td><span class="badge <?= badge_class($r['status']) ?>"><?= e($r['status']) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <section class="panel">
    <div class="panel-head"><div><h3>Invoices needing attention</h3><p>Overdue first, then by due date</p></div><a href="index.php?page=invoices">View all →</a></div>
    <?php if (!$attention): ?>
      <div class="empty">No outstanding invoices.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($attention as $r): ?>
        <div class="list-row">
          <div><b><?= e($r['invoice_number']) ?></b><small><?= e($r['customer_name']) ?> · Due <?= e($r['due_date'] ?: 'upon receipt') ?></small></div>
          <div class="right"><b><?= money($r['balance_due']) ?></b><small class="badge <?= badge_class($r['status']) ?>"><?= e($r['status']) ?></small></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<section class="panel quick-panel">
  <h3>Quick actions</h3>
  <div class="quick-actions">
    <a href="index.php?page=customer_new">＋ <span><b>Add customer</b><small>Create a customer record</small></span></a>
    <a href="index.php?page=job_new">⚒ <span><b>Record a job</b><small>Track a plumbing request</small></span></a>
    <a href="index.php?page=quote_new">▤ <span><b>New quotation</b><small>Generate a branded quote</small></span></a>
    <a href="index.php?page=invoice_new">▣ <span><b>New invoice</b><small>Create a customer invoice</small></span></a>
  </div>
</section>
