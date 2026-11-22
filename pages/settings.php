<?php
defined('APP_ROOT') || exit;
$s = settings($pdo);
$f = fn(string $k) => e(old($k, $s[$k] ?? ''));
?>
<section class="panel form-panel">
  <h3><?= icon('building') ?>Business identity and document defaults</h3>
  <p class="muted">These details appear on every new quotation and invoice. The prefixes set the numbering, e.g. prefix MP gives MP-<?= date('Y') ?>-0001.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="settings_save">
    <div class="form-grid">
      <label>Business name<input name="business_name" value="<?= $f('business_name') ?>" required minlength="2" maxlength="150"></label>
      <label>Tagline<input name="tagline" value="<?= $f('tagline') ?>" maxlength="180"></label>
      <label>Contact phone<input name="contact_phone" type="tel" value="<?= $f('contact_phone') ?>" maxlength="30"></label>
      <label>Business email<input type="email" name="business_email" value="<?= $f('business_email') ?>" maxlength="150"></label>
      <label class="span-2">Business address<textarea name="business_address" rows="2" maxlength="500"><?= $f('business_address') ?></textarea></label>
      <label>Bank name<input name="bank_name" value="<?= $f('bank_name') ?>" maxlength="80"></label>
      <label>Account name<input name="account_name" value="<?= $f('account_name') ?>" maxlength="120"></label>
      <label class="span-2">Account number<input name="account_number" value="<?= $f('account_number') ?>" maxlength="30" inputmode="numeric"></label>
      <label class="span-2">Payment terms<textarea name="payment_terms" rows="2" maxlength="255"><?= $f('payment_terms') ?></textarea></label>
      <label class="span-2">Standard document footer<input name="footer_text" value="<?= $f('footer_text') ?>" maxlength="255"></label>
      <label>Quotation prefix<input name="quotation_prefix" value="<?= $f('quotation_prefix') ?>" required maxlength="12" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*"></label>
      <label>Invoice prefix<input name="invoice_prefix" value="<?= $f('invoice_prefix') ?>" required maxlength="12" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*"></label>
    </div>
    <div class="alert warning mt"><?= icon('info') ?>For the public demo, keep the placeholder bank and phone details unless the owner has agreed to show the real ones.</div>
    <div class="form-actions"><button class="btn primary"><?= icon('check') ?>Save business settings</button></div>
  </form>
</section>
