<?php
defined('APP_ROOT') || exit;
$cid = my_customer_id();
$s = $pdo->prepare("SELECT j.*, u.full_name AS plumber_name FROM jobs j LEFT JOIN users u ON u.user_id = j.assigned_to
    WHERE j.customer_id = ? ORDER BY CASE WHEN j.status IN ('Pending', 'In Progress') THEN 0 ELSE 1 END, j.job_id DESC LIMIT 5");
$s->execute([$cid]);
$jobs = $s->fetchAll();
$unread = unread_counts($pdo, array_column($jobs, 'job_id'));
$inv = $pdo->prepare("SELECT * FROM invoices WHERE customer_id = ? AND status NOT IN ('Draft', 'Cancelled') ORDER BY invoice_id DESC");
$inv->execute([$cid]);
$invoices = $inv->fetchAll();
$pending = pending_submissions($pdo, $cid);
$due = array_filter($invoices, fn($i) => (float)$i['balance_due'] > 0);
$balance = array_sum(array_map(fn($i) => (float)$i['balance_due'], $due));
$active = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE customer_id = ? AND status IN ('Pending', 'In Progress')");
$active->execute([$cid]);
$firstName = explode(' ', current_user()['full_name'])[0];
?>
<section class="welcome">
  <div>
    <span class="eyebrow">Customer portal</span>
    <h2>Welcome, <?= e($firstName) ?>.</h2>
    <p>Need a plumber? Send a request and we will assign one right away. You can chat with them and share your location.</p>
  </div>
  <div class="actions-row">
    <a class="btn secondary" href="index.php?page=quote_request"><?= icon('file-text') ?>Request a quotation</a>
    <a class="btn accent" href="index.php?page=request_new"><?= icon('plus') ?>Request a plumber</a>
  </div>
</section>

<div class="stats-grid">
  <a class="stat-card" href="index.php?page=requests"><span class="stat-icon"><?= icon('wrench', 'lg') ?></span><span>Active requests</span><strong><?= (int)$active->fetchColumn() ?></strong><small>Pending or in progress</small></a>
  <a class="stat-card copper" href="index.php?page=billing"><span class="stat-icon"><?= icon('receipt', 'lg') ?></span><span>Balance due</span><strong><?= money($balance) ?></strong><small><?= count($due) ?> unpaid invoice(s)</small></a>
  <a class="stat-card" href="index.php?page=billing"><span class="stat-icon"><?= icon('clock', 'lg') ?></span><span>Awaiting verification</span><strong><?= count($pending) ?></strong><small>Proofs we are checking</small></a>
  <a class="stat-card good" href="index.php?page=requests"><span class="stat-icon"><?= icon('message', 'lg') ?></span><span>Unread messages</span><strong data-unread-total><?= total_unread($pdo) ?></strong><small>From your plumber or our office</small></a>
</div>

<section class="panel">
  <div class="panel-head"><div><h3><?= icon('droplet') ?>What do you need help with?</h3><p>Choose a service to start a request.</p></div></div>
  <div class="quick-actions">
    <?php foreach (SERVICE_TYPES as $service => $ic): if ($service === 'Other') continue; ?>
      <a href="index.php?page=request_new&amp;service=<?= e(rawurlencode($service)) ?>"><span class="q-icon"><?= icon($ic) ?></span><span><b><?= e($service) ?></b><small>Request a plumber</small></span></a>
    <?php endforeach; ?>
  </div>
</section>

<div class="two-col">
  <section class="panel">
    <div class="panel-head"><div><h3><?= icon('wrench') ?>Your requests</h3><p>Track progress and chat with your plumber</p></div><a href="index.php?page=requests">View all <?= icon('arrow-right') ?></a></div>
    <?php if (!$jobs): ?>
      <div class="empty"><?= icon('wrench') ?>You have not made any requests yet.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($jobs as $j): ?>
        <div class="list-row">
          <div>
            <a href="index.php?page=job_view&amp;id=<?= (int)$j['job_id'] ?>"><b><?= e($j['service_type'] ?: 'Plumbing job') ?></b></a>
            <small><?= e($j['job_reference']) ?> · <?= $j['plumber_name'] ? 'Plumber: ' . e($j['plumber_name']) : 'Assigning a plumber' ?></small>
          </div>
          <div class="right"><?= status_badge($j['status']) ?><?php if (!empty($unread[(int)$j['job_id']])): ?><span class="unread" title="Unread messages"><?= (int)$unread[(int)$j['job_id']] ?></span><?php endif; ?></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <section class="panel">
    <div class="panel-head"><div><h3><?= icon('receipt') ?>Invoices to pay</h3><p>Pay by EFT, then upload your proof of payment</p></div><a href="index.php?page=billing">View all <?= icon('arrow-right') ?></a></div>
    <?php if (!$due): ?>
      <div class="empty"><?= icon('check-circle') ?>You are all paid up. Thank you.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($due as $i): $st = customer_invoice_status($i, $pending); ?>
        <div class="list-row">
          <div><b><?= e($i['invoice_number']) ?></b><small>Due <?= e($i['due_date'] ?: 'upon receipt') ?> · <?= money($i['balance_due']) ?></small></div>
          <div class="right"><?= status_badge($st) ?>
            <?php if ($st !== 'Awaiting verification'): ?><a class="btn primary small" href="index.php?page=pay&amp;invoice=<?= (int)$i['invoice_id'] ?>"><?= icon('upload') ?>Send proof</a><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
