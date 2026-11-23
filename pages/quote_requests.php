<?php
defined('APP_ROOT') || exit;
$filter = ($_GET['show'] ?? '') === 'all' ? 'all' : 'new';
$rows = $pdo->query("SELECT qr.*, c.customer_name, c.phone, q.quotation_number FROM quote_requests qr
    JOIN customers c ON c.customer_id = qr.customer_id
    LEFT JOIN quotations q ON q.quotation_id = qr.quotation_id"
    . ($filter === 'new' ? " WHERE qr.status = 'New'" : '') . ' ORDER BY qr.request_id ' . ($filter === 'new' ? 'ASC' : 'DESC'))->fetchAll();
?>
<div class="page-actions">
  <div class="filter-tabs">
    <a class="<?= $filter === 'new' ? 'active' : '' ?>" href="index.php?page=quote_requests">Waiting for a quotation</a>
    <a class="<?= $filter === 'all' ? 'active' : '' ?>" href="index.php?page=quote_requests&amp;show=all">All requests</a>
  </div>
  <p class="muted">Sent by customers through the portal. Only the office sees these, not plumbers.</p>
</div>
<?php if (!$rows): ?>
  <section class="panel empty-state"><?= icon('check-circle') ?><h3><?= $filter === 'new' ? 'No quotation requests waiting' : 'No quotation requests yet' ?></h3></section>
<?php endif; ?>
<?php foreach ($rows as $q): $rid = (int)$q['request_id']; ?>
  <section class="panel review-card">
    <div class="top">
      <div>
        <span class="eyebrow">Request #<?= $rid ?> · <?= e(date('d M Y H:i', strtotime((string)$q['created_at']))) ?></span>
        <h3 class="mt0"><?= e($q['service_type']) ?> · <?= e($q['customer_name']) ?></h3>
        <span class="cell-sub"><?= nl2br(e($q['description'])) ?></span>
        <span class="cell-sub"><?= icon('map-pin') ?> <?= e($q['job_address']) ?><?= $q['preferred_date'] ? ' · Preferred date ' . e($q['preferred_date']) : '' ?><?= $q['phone'] ? ' · ' . e($q['phone']) : '' ?></span>
      </div>
      <div class="right"><?= status_badge($q['status'] === 'New' ? 'Pending' : ($q['status'] === 'Quoted' ? 'Accepted' : 'Rejected')) ?>
        <?php if ($q['quotation_number']): ?><a href="index.php?page=print&amp;type=quotation&amp;id=<?= (int)$q['quotation_id'] ?>" target="_blank" rel="noopener"><?= e($q['quotation_number']) ?></a><?php endif; ?>
        <?php if ($q['status'] === 'Declined'): ?><small><?= e($q['office_note']) ?></small><?php endif; ?>
      </div>
    </div>
    <?php if ($q['status'] === 'New'): ?>
      <div class="button-row">
        <a class="btn primary small" href="index.php?page=quote_new&amp;request=<?= $rid ?>"><?= icon('file-text') ?>Create quotation</a>
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="quote_request_decline">
        <input type="hidden" name="request_id" value="<?= $rid ?>">
        <input name="office_note" maxlength="255" required placeholder="Reason, e.g. we do not offer this service" aria-label="Reason for declining">
        <button class="btn danger small"><?= icon('x') ?>Decline</button>
      </form>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
