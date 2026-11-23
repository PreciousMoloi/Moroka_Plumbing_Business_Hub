<?php
defined('APP_ROOT') || exit;
$c = $pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
$c->execute([my_customer_id()]);
$me = $c->fetch() ?: [];
$r = $pdo->prepare('SELECT qr.*, q.quotation_number, q.total FROM quote_requests qr
    LEFT JOIN quotations q ON q.quotation_id = qr.quotation_id
    WHERE qr.customer_id = ? ORDER BY qr.request_id DESC');
$r->execute([my_customer_id()]);
$requests = $r->fetchAll();
$chosen = old('service_type', is_string($_GET['service'] ?? null) ? $_GET['service'] : '');
?>
<div class="split">
  <section class="panel form-panel">
    <div class="panel-head"><div><h3><?= icon('file-text') ?>Request a quotation</h3><p>Tell us about the work. Our office prepares your quotation; nobody is sent out yet.</p></div></div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="quote_request_create">
      <span class="eyebrow">1. What work do you need?</span>
      <div class="service-grid" role="radiogroup" aria-label="Service">
        <?php foreach (SERVICE_TYPES as $service => $ic): ?>
          <label class="service-option"><input type="radio" name="service_type" value="<?= e($service) ?>" required <?= $chosen === $service ? 'checked' : '' ?>><span><?= icon($ic) ?><?= e($service) ?></span></label>
        <?php endforeach; ?>
      </div>
      <span class="eyebrow">2. Details</span>
      <div class="form-grid mt">
        <label class="span-2">Describe the work<textarea name="description" rows="4" required minlength="5" maxlength="2000" placeholder="e.g. Retile the bathroom floor, about 6 square metres, and replace the shower mixer."><?= e(old('description')) ?></textarea></label>
        <label class="span-2">Address where the work is needed<textarea name="job_address" rows="2" required minlength="5" maxlength="500"><?= e(old('job_address', $me['address'] ?? '')) ?></textarea></label>
        <label>Preferred date <span class="hint">(optional)</span><input type="date" name="preferred_date" min="<?= today() ?>" value="<?= e(old('preferred_date')) ?>"></label>
      </div>
      <div class="form-actions"><button class="btn primary"><?= icon('send') ?>Send quotation request</button></div>
    </form>
  </section>

  <section class="panel">
    <h3><?= icon('clock') ?>Your quotation requests</h3>
    <?php if (!$requests): ?>
      <div class="empty"><?= icon('file-text') ?>No quotation requests yet.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($requests as $q): ?>
        <div class="list-row" data-quote-request="<?= (int)$q['request_id'] ?>">
          <div>
            <b><?= e($q['service_type']) ?></b>
            <small>Sent <?= e(date('d M Y', strtotime((string)$q['created_at']))) ?> · <?= e(mb_strimwidth($q['description'], 0, 60, '…')) ?></small>
            <?php if ($q['status'] === 'Declined' && $q['office_note']): ?><small class="badge bad"><?= icon('info') ?><?= e($q['office_note']) ?></small><?php endif; ?>
          </div>
          <div class="right">
            <?= status_badge($q['status'] === 'New' ? 'With our office' : ($q['status'] === 'Quoted' ? 'Quotation ready' : 'Declined')) ?>
            <?php if ($q['status'] === 'Quoted' && $q['quotation_id']): ?>
              <a class="btn primary small" href="index.php?page=print&amp;type=quotation&amp;id=<?= (int)$q['quotation_id'] ?>" target="_blank" rel="noopener"><?= icon('eye') ?><?= e($q['quotation_number']) ?> · <?= money($q['total']) ?></a>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
