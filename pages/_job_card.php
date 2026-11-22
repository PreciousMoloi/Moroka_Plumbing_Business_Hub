<?php
defined('APP_ROOT') || exit;
// One job as a card. Expects $j (job row with customer_name, customer_phone) and $unread (array).
$jid = (int)$j['job_id'];
$open = in_array($j['status'], ['Pending', 'In Progress'], true);
?>
<article class="job-card <?= $j['urgency'] === 'Emergency' ? 'emergency' : '' ?>">
  <header>
    <div>
      <span class="ref"><?= e($j['job_reference']) ?></span>
      <h4><?= e($j['service_type'] ?: 'Plumbing job') ?></h4>
    </div>
    <div class="right"><?= status_badge($j['status']) ?><?= urgency_badge($j['urgency']) ?></div>
  </header>
  <div class="meta">
    <span><?= icon('user') ?><?= e($j['customer_name']) ?></span>
    <?php if (!empty($j['customer_phone'])): ?><span><?= icon('phone') ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string)$j['customer_phone'])) ?>"><?= e($j['customer_phone']) ?></a></span><?php endif; ?>
    <span><?= icon('map-pin') ?><?= e($j['job_address'] ?: 'Address not given yet') ?></span>
    <span><?= icon('calendar') ?><?= e($j['scheduled_date'] ? date('D, d M Y', strtotime($j['scheduled_date'])) : 'Not scheduled') ?></span>
  </div>
  <footer>
    <a class="btn primary small" href="index.php?page=job_view&amp;id=<?= $jid ?>"><?= icon('message') ?>Open job<?php if (!empty($unread[$jid])): ?> <span class="unread"><?= (int)$unread[$jid] ?></span><?php endif; ?></a>
    <?php if ($j['location_lat'] !== null): ?>
      <a class="btn secondary small" href="<?= e(maps_url((float)$j['location_lat'], (float)$j['location_lng'])) ?>" target="_blank" rel="noopener"><?= icon('navigation') ?>Navigate</a>
    <?php endif; ?>
    <?php if (role() === 'plumber' && $open): ?>
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="job_status">
        <input type="hidden" name="job_id" value="<?= $jid ?>">
        <input type="hidden" name="return" value="dashboard">
        <?php if ($j['status'] === 'Pending'): ?>
          <input type="hidden" name="status" value="In Progress"><button class="btn secondary small"><?= icon('wrench') ?>Start job</button>
        <?php else: ?>
          <input type="hidden" name="status" value="Completed"><button class="btn good small"><?= icon('check') ?>Mark complete</button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </footer>
</article>
