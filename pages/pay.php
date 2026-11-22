<?php
defined('APP_ROOT') || exit;
$s = $pdo->prepare("SELECT * FROM invoices WHERE invoice_id = ? AND customer_id = ? AND status NOT IN ('Draft', 'Cancelled')");
$s->execute([(int)($_GET['invoice'] ?? post_str('invoice_id')), my_customer_id()]);
$inv = $s->fetch();
if (!$inv) {
    http_response_code(404);
    echo '<section class="panel empty-state">' . icon('search') . '<h3>Invoice not found</h3><a class="btn secondary" href="index.php?page=billing">Back to invoices</a></section>';
    return;
}
$set = settings($pdo);
$pending = pending_submissions($pdo, my_customer_id());
$waiting = !empty($pending[(int)$inv['invoice_id']]);
?>
<div class="page-actions"><a class="btn secondary small" href="index.php?page=billing"><?= icon('arrow-left') ?>Back to invoices</a></div>
<div class="split">
  <div>
    <div class="bank-card">
      <span class="eyebrow">Pay by EFT</span>
      <dl>
        <div><dt>Amount due</dt><dd><?= money($inv['balance_due']) ?></dd></div>
        <div><dt>Reference</dt><dd><?= e($inv['invoice_number']) ?> <button type="button" class="copy-btn" data-copy="<?= e($inv['invoice_number']) ?>" aria-label="Copy reference" title="Copy reference"><?= icon('copy') ?></button></dd></div>
        <div><dt>Bank</dt><dd><?= e($set['bank_name'] ?? '') ?></dd></div>
        <div><dt>Account name</dt><dd><?= e($set['account_name'] ?? '') ?></dd></div>
        <div><dt>Account number</dt><dd><?= e($set['account_number'] ?? '') ?> <button type="button" class="copy-btn" data-copy="<?= e(preg_replace('/\s+/', '', (string)($set['account_number'] ?? ''))) ?>" aria-label="Copy account number" title="Copy account number"><?= icon('copy') ?></button></dd></div>
      </dl>
    </div>
    <section class="panel">
      <h3><?= icon('info') ?>How it works</h3>
      <div class="list-rows">
        <div class="list-row"><div><b>1. Pay by EFT</b><small>Use the invoice number as your reference.</small></div></div>
        <div class="list-row"><div><b>2. Upload your proof</b><small>A PDF or a photo of the bank confirmation, up to 5 MB.</small></div></div>
        <div class="list-row"><div><b>3. We verify it</b><small>Your invoice shows "Awaiting verification", then Paid once confirmed.</small></div></div>
      </div>
    </section>
  </div>
  <section class="panel form-panel">
    <div class="panel-head"><div><h3><?= icon('upload') ?>Send proof of payment</h3><p>Invoice <?= e($inv['invoice_number']) ?> · balance <?= money($inv['balance_due']) ?></p></div></div>
    <?php if ($waiting): ?>
      <div class="alert info"><?= icon('clock') ?><span>We already received your proof for this invoice and are verifying it.</span></div>
    <?php elseif ((float)$inv['balance_due'] <= 0): ?>
      <div class="alert success"><?= icon('check-circle') ?><span>This invoice is paid in full. Thank you.</span></div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" action="index.php?page=pay&amp;invoice=<?= (int)$inv['invoice_id'] ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="submission_create">
      <input type="hidden" name="invoice_id" value="<?= (int)$inv['invoice_id'] ?>">
      <div class="form-grid">
        <label>Amount paid (R)<input type="number" name="amount" min="0.01" step="0.01" max="<?= e($inv['balance_due']) ?>" value="<?= e(old('amount', number_format((float)$inv['balance_due'], 2, '.', ''))) ?>" required></label>
        <label>Payment date<input type="date" name="payment_date" max="<?= today() ?>" value="<?= e(old('payment_date', today())) ?>" required></label>
        <label>Payment method
          <select name="payment_method">
            <?php foreach (['EFT' => 'EFT / bank transfer', 'Cash' => 'Cash deposit', 'Card' => 'Card', 'Other' => 'Other'] as $v => $l): ?>
              <option value="<?= $v ?>" <?= selected($v, old('payment_method', 'EFT')) ?>><?= e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Reference used<input name="reference" maxlength="100" value="<?= e(old('reference', $inv['invoice_number'])) ?>"></label>
        <label class="span-2">Proof of payment <span class="hint">(PDF, JPG or PNG, up to 5 MB)</span>
          <input type="file" name="proof" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
        </label>
        <label class="span-2">Note <span class="hint">(optional)</span><textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes')) ?></textarea></label>
      </div>
      <div class="form-actions"><button class="btn primary"><?= icon('upload') ?>Send proof of payment</button></div>
    </form>
    <?php endif; ?>
  </section>
</div>
