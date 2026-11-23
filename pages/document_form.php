<?php
defined('APP_ROOT') || exit;

$isQ = $page === 'quote_new';
$customers = $pdo->query('SELECT customer_id, customer_name FROM customers ORDER BY customer_name')->fetchAll();
$jobs = $pdo->query("SELECT j.job_id, j.job_reference, j.customer_id, c.customer_name FROM jobs j
    JOIN customers c ON c.customer_id = j.customer_id WHERE j.status <> 'Cancelled' ORDER BY j.created_at DESC, j.job_id DESC")->fetchAll();

// After a validation error, show the line items exactly as they were typed.
$lines = [];
$postedDescs = $_POST['item_description'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($postedDescs)) {
    $postedQtys = is_array($_POST['item_qty'] ?? null) ? array_values($_POST['item_qty']) : [];
    $postedPrices = is_array($_POST['item_price'] ?? null) ? array_values($_POST['item_price']) : [];
    foreach (array_slice(array_values($postedDescs), 0, 50) as $i => $d) {
        $q = $postedQtys[$i] ?? '1';
        $p = $postedPrices[$i] ?? '0';
        $lines[] = [is_string($d) ? $d : '', is_string($q) ? $q : '1', is_string($p) ? $p : '0'];
    }
}
// Answering a customer's quotation request: pre-select the customer and describe the work.
$fromRequest = null;
$requestId = (int)($_POST['quote_request_id'] ?? ($_GET['request'] ?? 0));
if ($isQ && $requestId > 0) {
    $rq = $pdo->prepare("SELECT qr.*, c.customer_name FROM quote_requests qr JOIN customers c ON c.customer_id = qr.customer_id
        WHERE qr.request_id = ? AND qr.status = 'New'");
    $rq->execute([$requestId]);
    $fromRequest = $rq->fetch() ?: null;
}
if (!$lines) {
    $lines = [[$fromRequest ? (string)$fromRequest['service_type'] : '', '1', '0']];
}
$defaultCustomer = $fromRequest['customer_id'] ?? '';
$defaultNotes = $fromRequest ? mb_strimwidth('Quotation for your request: ' . $fromRequest['description'], 0, 990, '…') : '';
?>
<section class="panel form-panel">
  <h3><?= icon($isQ ? 'file-text' : 'receipt') ?><?= $isQ ? 'Quotation details' : 'Invoice details' ?></h3>
  <?php if (!$customers): ?>
    <div class="alert warning">Add a customer before creating a document. <a href="index.php?page=customer_new">Add customer</a></div>
  <?php else: ?>
  <form method="post" id="document-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="document_create">
    <input type="hidden" name="doc_type" value="<?= $isQ ? 'quotation' : 'invoice' ?>">
    <?php if ($fromRequest): ?>
      <input type="hidden" name="quote_request_id" value="<?= (int)$fromRequest['request_id'] ?>">
      <div class="alert info"><?= icon('bell') ?><span>Answering <b><?= e($fromRequest['customer_name']) ?></b>'s request for <b><?= e($fromRequest['service_type']) ?></b>: <?= e(mb_strimwidth($fromRequest['description'], 0, 160, '…')) ?></span></div>
    <?php endif; ?>
    <div class="form-grid">
      <label>Customer
        <select name="customer_id" required>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int)$c['customer_id'] ?>" <?= selected($c['customer_id'], old('customer_id', $defaultCustomer)) ?>><?= e($c['customer_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Related job
        <select name="job_id">
          <option value="">Not linked</option>
          <?php foreach ($jobs as $jb): ?>
            <option value="<?= (int)$jb['job_id'] ?>" <?= selected($jb['job_id'], old('job_id')) ?>><?= e($jb['job_reference'] . ' · ' . $jb['customer_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Issue date<input type="date" name="issue_date" value="<?= e(old('issue_date', today())) ?>" required></label>
      <?php if ($isQ): ?>
        <label>Valid until<input type="date" name="valid_until" value="<?= e(old('valid_until')) ?>"></label>
      <?php else: ?>
        <label>Payment due date (empty = upon receipt)<input type="date" name="due_date" value="<?= e(old('due_date')) ?>"></label>
      <?php endif; ?>
    </div>
    <div class="items-head"><h3>Line items</h3><button type="button" class="btn secondary small" id="add-item"><?= icon('plus') ?>Add line</button></div>
    <div id="line-items">
      <?php foreach ($lines as [$ld, $lq, $lp]): ?>
      <div class="line-item">
        <label>Description<input name="item_description[]" value="<?= e($ld) ?>" required maxlength="255"></label>
        <label>Qty<input type="number" name="item_qty[]" value="<?= e($lq) ?>" min="0.01" max="100000" step="0.01" required></label>
        <label>Unit price (R)<input type="number" name="item_price[]" value="<?= e($lp) ?>" min="0" max="10000000" step="0.01" required></label>
        <button type="button" class="remove-line" aria-label="Remove line"><?= icon('x') ?></button>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="total-preview">Estimated total <strong id="total-preview">R 0.00</strong></div>
    <label>Notes<textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes', $defaultNotes)) ?></textarea></label>
    <div class="form-actions">
      <a class="btn secondary" href="index.php?page=<?= $isQ ? 'quotations' : 'invoices' ?>">Cancel</a>
      <button class="btn primary"><?= icon('check') ?>Generate <?= $isQ ? 'quotation' : 'invoice' ?></button>
    </div>
  </form>
  <?php endif; ?>
</section>
