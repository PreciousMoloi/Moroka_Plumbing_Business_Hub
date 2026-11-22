<?php
defined('APP_ROOT') || exit;
$rows = $pdo->query('SELECT p.*, i.invoice_number, c.customer_name, u.full_name FROM payments p
    JOIN invoices i ON i.invoice_id = p.invoice_id
    JOIN customers c ON c.customer_id = i.customer_id
    JOIN users u ON u.user_id = p.recorded_by
    ORDER BY p.payment_date DESC, p.payment_id DESC')->fetchAll();
$open = $pdo->query("SELECT i.invoice_id, i.invoice_number, i.balance_due, c.customer_name FROM invoices i
    JOIN customers c ON c.customer_id = i.customer_id
    WHERE i.balance_due > 0 AND i.status <> 'Cancelled' ORDER BY i.due_date IS NULL, i.due_date, i.invoice_id")->fetchAll();
$selectedInvoice = old('invoice_id', (string)(int)($_GET['invoice'] ?? 0));
?>
<div class="two-col">
  <section class="panel form-panel">
    <h3>Record a payment</h3>
    <?php if (!$open): ?>
      <div class="empty">There are no outstanding invoices.</div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="payment_save">
      <label>Invoice
        <select name="invoice_id" required>
          <?php foreach ($open as $i): ?>
            <option value="<?= (int)$i['invoice_id'] ?>" <?= selected($i['invoice_id'], $selectedInvoice) ?>><?= e($i['invoice_number'] . ' · ' . $i['customer_name'] . ' · Balance ' . money($i['balance_due'])) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Amount received (R)<input type="number" name="amount" value="<?= e(old('amount')) ?>" min="0.01" step="0.01" required></label>
      <label>Payment date<input type="date" name="payment_date" value="<?= e(old('payment_date', today())) ?>" max="<?= today() ?>" required></label>
      <label>Payment method
        <select name="payment_method">
          <?php foreach (['EFT', 'Cash', 'Card', 'Other'] as $m): ?>
            <option <?= selected($m, old('payment_method', 'EFT')) ?>><?= $m ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Payment reference<input name="reference" value="<?= e(old('reference')) ?>" maxlength="100"></label>
      <label>Proof of payment (optional: PDF, JPG or PNG, max 5 MB)
        <input type="file" name="proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
      </label>
      <label>Notes<textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes')) ?></textarea></label>
      <button class="btn primary full">Save payment</button>
    </form>
    <?php endif; ?>
  </section>

  <section class="panel">
    <h3>Payment history</h3>
    <div class="list-rows">
    <?php foreach ($rows as $r): ?>
      <div class="list-row">
        <div>
          <b><?= e($r['invoice_number']) ?> · <?= e($r['customer_name']) ?></b>
          <small><?= e($r['payment_date']) ?> · <?= e($r['payment_method']) ?><?= $r['reference'] ? ' · ' . e($r['reference']) : '' ?></small>
          <?php if ($r['proof_file']): ?>
            <small><a href="index.php?page=proof&amp;id=<?= (int)$r['payment_id'] ?>" target="_blank" rel="noopener">View proof of payment</a></small>
          <?php endif; ?>
          <form method="post" enctype="multipart/form-data" class="proof-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="payment_proof">
            <input type="hidden" name="payment_id" value="<?= (int)$r['payment_id'] ?>">
            <input type="file" name="proof" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Proof of payment file">
            <button class="link-btn"><?= $r['proof_file'] ? 'Replace proof' : 'Attach proof' ?></button>
          </form>
        </div>
        <div class="right"><b><?= money($r['amount']) ?></b><small><?= e($r['full_name']) ?></small></div>
      </div>
    <?php endforeach; ?>
    <?php if (!$rows): ?><div class="empty">No payments recorded.</div><?php endif; ?>
    </div>
  </section>
</div>
