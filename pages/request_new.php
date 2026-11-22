<?php
defined('APP_ROOT') || exit;
$c = $pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
$c->execute([my_customer_id()]);
$me = $c->fetch() ?: [];
$chosen = old('service_type', is_string($_GET['service'] ?? null) ? $_GET['service'] : '');
$urgency = old('urgency', 'Normal');
?>
<section class="panel form-panel">
  <div class="panel-head"><div><h3><?= icon('wrench') ?>Request a plumber</h3><p>Tell us what is wrong. A plumber is assigned straight away and you can chat with them on the next screen.</p></div></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="request_create">
    <input type="hidden" name="latitude" value="<?= e(old('latitude')) ?>">
    <input type="hidden" name="longitude" value="<?= e(old('longitude')) ?>">
    <input type="hidden" name="accuracy" value="<?= e(old('accuracy')) ?>">

    <span class="eyebrow">1. What do you need?</span>
    <div class="service-grid" role="radiogroup" aria-label="Service">
      <?php foreach (SERVICE_TYPES as $service => $ic): ?>
        <label class="service-option"><input type="radio" name="service_type" value="<?= e($service) ?>" required <?= $chosen === $service ? 'checked' : '' ?>><span><?= icon($ic) ?><?= e($service) ?></span></label>
      <?php endforeach; ?>
    </div>

    <span class="eyebrow">2. How urgent is it?</span>
    <div class="segmented" role="radiogroup" aria-label="Urgency">
      <label><input type="radio" name="urgency" value="Normal" <?= $urgency === 'Normal' ? 'checked' : '' ?>><span><?= icon('calendar') ?>Normal</span></label>
      <label><input type="radio" name="urgency" value="Urgent" <?= $urgency === 'Urgent' ? 'checked' : '' ?>><span><?= icon('clock') ?>Urgent (today)</span></label>
      <label><input type="radio" name="urgency" value="Emergency" <?= $urgency === 'Emergency' ? 'checked' : '' ?>><span class="em"><?= icon('zap') ?>Emergency</span></label>
    </div>

    <span class="eyebrow">3. Details</span>
    <div class="form-grid mt">
      <label class="span-2">Describe the problem<textarea name="description" rows="4" required minlength="5" maxlength="2000" placeholder="e.g. Water is leaking from the geyser in the roof and dripping through the ceiling."><?= e(old('description')) ?></textarea></label>
      <label class="span-2">Service address<textarea name="job_address" rows="2" required minlength="5" maxlength="500"><?= e(old('job_address', $me['address'] ?? '')) ?></textarea></label>
      <label>Preferred date <span class="hint">(optional)</span><input type="date" name="scheduled_date" min="<?= today() ?>" value="<?= e(old('scheduled_date')) ?>"></label>
      <div>
        <span class="eyebrow">Your location <span class="hint">(optional)</span></span>
        <div class="button-row mt0"><button type="button" class="btn secondary" data-locate><?= icon('map-pin') ?>Add my current location</button></div>
        <p class="tiny" data-locate-status><?= old('latitude') !== '' ? 'Location added.' : 'Helps your plumber find you quickly.' ?></p>
      </div>
    </div>
    <div class="form-actions">
      <a class="btn secondary" href="index.php">Cancel</a>
      <button class="btn primary"><?= icon('send') ?>Send request</button>
    </div>
  </form>
</section>
