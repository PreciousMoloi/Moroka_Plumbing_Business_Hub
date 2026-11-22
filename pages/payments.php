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
$proofs = $pdo->query("SELECT ps.*, i.invoice_number, i.balance_due, c.customer_name, u.full_name AS submitted_name
    FROM payment_submissions ps JOIN invoices i ON i.invoice_id = ps.invoice_id
    JOIN customers c ON c.customer_id = ps.customer_id JOIN users u ON u.user_id = ps.submitted_by
    WHERE ps.status = 'Pending' ORDER BY ps.submission_id")->fetchAll();
$selectedInvoice = old('invoice_id', (string)(int)($_GET['invoice'] ?? 0));
?>
<section class="panel" id="proofs">
  <div class="panel-head"><div><h3><?= icon('upload') ?>Proofs of payment to verify</h3><p>Sent by customers through the portal. Check the bank statement, then approve or reject.</p></div>
    <?php if ($proofs): ?><span class="badge copper"><?= count($proofs) ?> waiting</span><?php endif; ?></div>
  <?php if (!$proofs): ?>
    <div class="empty"><?= icon('check-circle') ?>Nothing waiting. New uploads appear here.</div>
  <?php endif; ?>
  <?php foreach ($proofs as $p): $sid = (int)$p['submission_id']; ?>
    <div class="review-card">
      <div class="top">
        <div>
          <b><?= e($p['invoice_number']) ?> · <?= e($p['customer_name']) ?></b>
          <span class="cell-sub">Customer says they paid <b><?= money($p['amount']) ?></b> on <?= e($p['payment_date']) ?> by <?= e($p['payment_method']) ?><?= $p['reference'] ? ', reference ' . e($p['reference']) : '' ?>. Balance due <?= money($p['balance_due']) ?>.</span>
          <?php if ($p['notes']): ?><span class="cell-sub">Note: <?= e($p['notes']) ?></span><?php endif; ?>
        </div>
        <a class="btn secondary small" href="index.php?page=submission_proof&amp;id=<?= $sid ?>" target="_blank" rel="noopener"><?= icon('eye') ?>View proof</a>
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="submission_review">
        <input type="hidden" name="submission_id" value="<?= $sid ?>">
        <input type="hidden" name="decision" value="approve">
        <input type="number" name="amount" step="0.01" min="0.01" value="<?= e(number_format((float)$p['amount'], 2, '.', '')) ?>" aria-label="Verified amount">
        <button class="btn good small"><?= icon('check') ?>Approve and record payment</button>
      </form>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="submission_review">
        <input type="hidden" name="submission_id" value="<?= $sid ?>">
        <input type="hidden" name="decision" value="reject">
        <input name="review_note" maxlength="255" placeholder="Reason, e.g. payment not received yet" aria-label="Reason for rejecting" required>
        <button class="btn danger small"><?= icon('x') ?>Reject</button>
      </form>
    </div>
  <?php endforeach; ?>
</section>

<div class="two-col">
  <section class="panel form-panel">
    <h3><?= icon('wallet') ?>Record a payment</h3>
    <?php if (!$open): ?>
      <div class="empty"><?= icon('check-circle') ?>There are no outstanding invoices.</div>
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
      <div class="form-grid">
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
      </div>
      <label>Proof of payment <span class="hint">(optional: PDF, JPG or PNG, max 5 MB)</span>
        <input type="file" name="proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
      </label>
      <label>Notes<textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes')) ?></textarea></label>
      <button class="btn primary full"><?= icon('check') ?>Save payment</button>
    </form>
    <?php endif; ?>
  </section>

  <section class="panel">
    <h3><?= icon('chart') ?>Payment history</h3>
    <div class="list-rows">
    <?php foreach ($rows as $r): ?>
      <div class="list-row">
        <div>
          <b><?= e($r['invoice_number']) ?> · <?= e($r['customer_name']) ?></b>
          <small><?= e($r['payment_date']) ?> · <?= e($r['payment_method']) ?><?= $r['reference'] ? ' · ' . e($r['reference']) : '' ?></small>
          <?php if ($r['proof_file']): ?>
            <small><a href="index.php?page=proof&amp;id=<?= (int)$r['payment_id'] ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View proof of payment</a></small>
          <?php endif; ?>
          <form method="post" enctype="multipart/form-data" class="proof-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="payment_proof">
            <input type="hidden" name="payment_id" value="<?= (int)$r['payment_id'] ?>">
            <input type="file" name="proof" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Proof of payment file">
            <button class="link-btn"><?= icon('upload') ?><?= $r['proof_file'] ? 'Replace proof' : 'Attach proof' ?></button>
          </form>
        </div>
        <div class="right"><b><?= money($r['amount']) ?></b><small><?= e($r['full_name']) ?></small></div>
      </div>
    <?php endforeach; ?>
    <?php if (!$rows): ?><div class="empty"><?= icon('wallet') ?>No payments recorded.</div><?php endif; ?>
    </div>
  </section>
</div>
