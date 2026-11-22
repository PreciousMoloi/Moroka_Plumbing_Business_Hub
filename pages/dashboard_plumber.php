<?php
defined('APP_ROOT') || exit;
$me = (int)current_user()['user_id'];
$s = $pdo->prepare("SELECT j.*, c.customer_name, c.phone AS customer_phone FROM jobs j JOIN customers c ON c.customer_id = j.customer_id
    WHERE j.assigned_to = ? AND j.status IN ('Pending', 'In Progress')
    ORDER BY CASE j.urgency WHEN 'Emergency' THEN 0 WHEN 'Urgent' THEN 1 ELSE 2 END, j.scheduled_date IS NULL, j.scheduled_date, j.job_id");
$s->execute([$me]);
$jobs = $s->fetchAll();
$done = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE assigned_to = ? AND status = 'Completed' AND updated_at >= ?");
$done->execute([$me, date('Y-m-01 00:00:00')]);
$doneMonth = (int)$done->fetchColumn();
$urgent = count(array_filter($jobs, fn($j) => $j['urgency'] !== 'Normal'));
$today = count(array_filter($jobs, fn($j) => $j['scheduled_date'] === today()));
$unread = unread_counts($pdo, array_column($jobs, 'job_id'));
$firstName = explode(' ', current_user()['full_name'])[0];
?>
<section class="welcome">
  <div>
    <span class="eyebrow">Field team</span>
    <h2>Hi <?= e($firstName) ?>, here is your work.</h2>
    <p>Jobs are shared out automatically. Open a job to see the details, chat with the customer and update its progress.</p>
  </div>
  <div class="actions-row"><a class="btn secondary" href="index.php?page=jobs"><?= icon('wrench') ?>All my jobs</a></div>
</section>

<div class="stats-grid">
  <div class="stat-card"><span class="stat-icon"><?= icon('wrench', 'lg') ?></span><span>Open jobs</span><strong><?= count($jobs) ?></strong><small>Pending or in progress</small></div>
  <div class="stat-card bad"><span class="stat-icon"><?= icon('zap', 'lg') ?></span><span>Urgent</span><strong><?= $urgent ?></strong><small>Urgent or emergency</small></div>
  <div class="stat-card copper"><span class="stat-icon"><?= icon('calendar', 'lg') ?></span><span>Scheduled today</span><strong><?= $today ?></strong><small><?= date('l, d M') ?></small></div>
  <div class="stat-card good"><span class="stat-icon"><?= icon('check-circle', 'lg') ?></span><span>Completed this month</span><strong><?= $doneMonth ?></strong><small>Nice work</small></div>
</div>

<?php if (!$jobs): ?>
  <section class="panel empty-state"><?= icon('check-circle') ?><h3>No open jobs right now</h3><p class="muted">New jobs appear here as soon as they are assigned to you.</p></section>
<?php else: ?>
  <div class="job-cards">
    <?php foreach ($jobs as $j) { require __DIR__ . '/_job_card.php'; } ?>
  </div>
<?php endif; ?>
