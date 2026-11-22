<?php
defined('APP_ROOT') || exit;

$job = accessible_job($pdo, (int)($_GET['id'] ?? 0));
if (!$job) {
    http_response_code(404);
    echo '<section class="panel empty-state">' . icon('search') . '<h3>Job not found</h3><a class="btn secondary" href="index.php">Back to dashboard</a></section>';
    return;
}
$jid = (int)$job['job_id'];
$messages = job_messages($pdo, $jid);
mark_messages_read($pdo, $jid);
$lastId = $messages ? end($messages)['id'] : 0;
$isCustomer = role() === 'customer';
$cancelled = $job['status'] === 'Cancelled';

// Progress: Received -> Plumber assigned -> In progress -> Completed
$steps = ['Request received', 'Plumber assigned', 'Work in progress', 'Completed'];
$done = $job['assigned_to'] ? 2 : 1;            // steps finished so far
if ($job['status'] === 'Completed') { $done = 4; }

$plumbers = [];
if (is_office()) {
    $plumbers = $pdo->query("SELECT u.user_id, u.full_name,
        (SELECT COUNT(*) FROM jobs j WHERE j.assigned_to = u.user_id AND j.status IN ('Pending', 'In Progress')) AS open_jobs
        FROM users u WHERE u.role = 'plumber' AND u.is_active = 1 ORDER BY u.full_name")->fetchAll();
}
$back = $isCustomer ? 'requests' : 'jobs';
?>
<div class="page-actions">
  <a class="btn secondary small" href="index.php?page=<?= $back ?>"><?= icon('arrow-left') ?>Back</a>
  <div class="button-row">
    <?= status_badge($job['status']) ?><?= urgency_badge($job['urgency']) ?>
    <?php if (is_office()): ?><a class="btn secondary small" href="index.php?page=job_edit&amp;id=<?= $jid ?>"><?= icon('edit') ?>Edit job</a><?php endif; ?>
  </div>
</div>

<div class="split">
  <div class="stack">
    <section class="panel">
      <span class="eyebrow"><?= e($job['job_reference']) ?></span>
      <h2 class="mt0"><?= e($job['service_type'] ?: 'Plumbing job') ?></h2>
      <p class="muted"><?= nl2br(e($job['description'])) ?></p>
      <?php if ($cancelled): ?>
        <div class="alert warning"><?= icon('alert') ?><span>This job was cancelled.</span></div>
      <?php else: ?>
        <div class="progress" aria-label="Job progress">
          <?php foreach ($steps as $i => $label):
              $cls = $i < $done ? 'done' : ($i === $done ? 'current' : ''); ?>
            <div class="step <?= $cls ?>"><span class="dot"><?= icon('check') ?></span><?= e($label) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <dl class="detail-list">
        <div><?= icon('map-pin') ?><dt>Service address</dt><dd><?= e($job['job_address'] ?: 'Not given') ?>
          <?php if ($job['location_lat'] !== null): ?><br><a href="<?= e(maps_url((float)$job['location_lat'], (float)$job['location_lng'])) ?>" target="_blank" rel="noopener"><?= icon('navigation') ?> Latest shared location</a><?php endif; ?></dd></div>
        <div><?= icon('calendar') ?><dt><?= $isCustomer ? 'Preferred date' : 'Scheduled' ?></dt><dd><?= e($job['scheduled_date'] ? date('l, d M Y', strtotime($job['scheduled_date'])) : 'To be arranged') ?></dd></div>
        <?php if (!$isCustomer): ?>
          <div><?= icon('user') ?><dt>Customer</dt><dd><?= e($job['customer_name']) ?><?php if ($job['customer_phone']): ?> · <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string)$job['customer_phone'])) ?>"><?= e($job['customer_phone']) ?></a><?php endif; ?></dd></div>
        <?php endif; ?>
        <div><?= icon('info') ?><dt>Received via</dt><dd><?= e($job['source_channel']) ?> · <?= e(date('d M Y', strtotime((string)$job['created_at']))) ?></dd></div>
      </dl>
    </section>

    <section class="panel">
      <h3><?= icon('wrench') ?>Your plumber</h3>
      <?php if ($job['assigned_to']): ?>
        <div class="person">
          <span class="avatar"><?= e(mb_strtoupper(mb_substr((string)$job['plumber_name'], 0, 1))) ?></span>
          <div><b><?= e($job['plumber_name']) ?></b><small>Moroka Plumbing technician</small></div>
          <?php if ($job['plumber_phone']): ?><a class="btn secondary small" href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string)$job['plumber_phone'])) ?>"><?= icon('phone') ?>Call</a><?php endif; ?>
        </div>
      <?php else: ?>
        <div class="empty"><?= icon('clock') ?>A plumber will be assigned shortly.</div>
      <?php endif; ?>

      <?php if (is_office()): ?>
        <form method="post" class="mt">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="job_save">
          <?php foreach (['customer_id', 'description', 'job_address', 'scheduled_date', 'status', 'source_channel', 'service_type', 'urgency', 'notes'] as $f): ?>
            <input type="hidden" name="<?= $f ?>" value="<?= e($job[$f] ?? '') ?>">
          <?php endforeach; ?>
          <input type="hidden" name="job_id" value="<?= $jid ?>">
          <label>Assign plumber
            <select name="assign">
              <option value="auto">Automatic (fewest open jobs)</option>
              <option value="none" <?= !$job['assigned_to'] ? 'selected' : '' ?>>Nobody yet</option>
              <?php foreach ($plumbers as $p): ?>
                <option value="<?= (int)$p['user_id'] ?>" <?= selected($p['user_id'], $job['assigned_to']) ?>><?= e($p['full_name']) ?> (<?= (int)$p['open_jobs'] ?> open)</option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="btn secondary small"><?= icon('refresh') ?>Update assignment</button>
        </form>
      <?php endif; ?>

      <?php if (!$isCustomer && !$cancelled): ?>
        <form method="post" class="mt inline-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="job_status">
          <input type="hidden" name="job_id" value="<?= $jid ?>">
          <input type="hidden" name="return" value="job_view">
          <select name="status" aria-label="Job status">
            <?php foreach (role() === 'plumber' ? ['Pending', 'In Progress', 'Completed'] : ['Pending', 'In Progress', 'Completed', 'Cancelled'] as $st): ?>
              <option <?= selected($st, $job['status']) ?>><?= e($st) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn primary small"><?= icon('check') ?>Update status</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

  <section class="panel chat" id="chat" data-chat data-user="<?= (int)current_user()['user_id'] ?>" data-last="<?= (int)$lastId ?>" data-feed="index.php?page=messages&amp;job=<?= $jid ?>">
    <div class="chat-head">
      <span class="q-icon"><?= icon('message', 'lg') ?></span>
      <div><h3>Job chat</h3><small><?= $isCustomer ? 'Chat with your plumber and our office' : 'Customer, plumber and office' ?></small></div>
      <span class="live-dot" title="Updates automatically"></span>
    </div>
    <div class="chat-log" aria-live="polite">
      <?php if (!$messages): ?><div class="empty chat-empty"><?= icon('message') ?>No messages yet. Say hello.</div><?php endif; ?>
      <?php foreach ($messages as $m): ?>
        <div class="msg<?= $m['kind'] === 'system' ? ' system' : '' ?><?= $m['mine'] ? ' mine' : '' ?>" data-id="<?= $m['id'] ?>">
          <div class="bubble<?= $m['kind'] === 'location' ? ' loc' : '' ?>"><?php if ($m['kind'] === 'location' && $m['lat'] !== null): ?>
            <div class="loc-card">
              <div class="loc-top"><span class="pin"><?= icon('map-pin') ?></span><div><b>Shared location</b><br><small><?= sprintf('%.5f, %.5f', $m['lat'], $m['lng']) ?><?= $m['accuracy'] ? ' · ±' . (int)$m['accuracy'] . ' m' : '' ?></small></div></div>
              <?php if ($m['body'] !== ''): ?><span><?= e($m['body']) ?></span><?php endif; ?>
              <a href="<?= e(maps_url($m['lat'], $m['lng'])) ?>" target="_blank" rel="noopener"><?= icon('navigation') ?>Open in Google Maps</a>
            </div>
          <?php else: ?><?= e($m['body']) ?><?php endif; ?></div>
          <span class="meta"><?= $m['mine'] ? 'You' : e($m['sender'] . ' · ' . $m['role']) ?> · <?= e($m['time']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($cancelled): ?>
      <div class="chat-closed"><?= icon('lock') ?> This job was cancelled, so the chat is closed.</div>
    <?php else: ?>
      <form class="chat-form" method="post" action="index.php?page=job_view&amp;id=<?= $jid ?>" data-chat-form>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="message_send">
        <input type="hidden" name="job_id" value="<?= $jid ?>">
        <input type="hidden" name="latitude" value="">
        <input type="hidden" name="longitude" value="">
        <input type="hidden" name="accuracy" value="">
        <div class="row">
          <textarea name="body" rows="1" maxlength="<?= MESSAGE_MAX_LENGTH ?>" placeholder="Type a message…" aria-label="Message"></textarea>
          <button type="submit" class="btn primary" aria-label="Send"><?= icon('send') ?></button>
        </div>
        <div class="row">
          <button type="button" class="btn secondary small" data-share-location><?= icon('map-pin') ?>Share my current location</button>
          <span class="loc-status" role="status"></span>
        </div>
      </form>
    <?php endif; ?>
  </section>
</div>
