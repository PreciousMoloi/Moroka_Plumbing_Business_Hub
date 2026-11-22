<?php
defined('APP_ROOT') || exit;
// Variables from document_html(): $d (document row), $items, $s (settings), $isQ
?>
<section class="paper">
  <div class="paper-head">
    <div>
      <h1><?= e($s['business_name']) ?></h1>
      <p><?= e($s['tagline']) ?></p>
      <?php if (!empty($s['business_address'])): ?><p><?= nl2br(e($s['business_address'])) ?></p><?php endif; ?>
      <p><?= e($s['contact_phone']) ?><?= $s['business_email'] ? ' · ' . e($s['business_email']) : '' ?></p>
    </div>
    <div class="doc-label"><strong><?= $isQ ? 'QUOTATION' : 'INVOICE' ?></strong><small><?= e($d[$isQ ? 'quotation_number' : 'invoice_number']) ?></small></div>
  </div>
  <div class="paper-meta">
    <div>
      <small>BILL TO</small>
      <b><?= e($d['customer_name']) ?></b>
      <span><?= e($d['customer_address'] ?? '') ?></span>
      <span><?= e($d['phone'] ?? '') ?></span>
    </div>
    <div>
      <small>DOCUMENT DETAILS</small>
      <span>Issue date: <?= e($d['issue_date']) ?></span>
      <?php if ($isQ && $d['valid_until']): ?>
        <span>Valid until: <?= e($d['valid_until']) ?></span>
      <?php elseif (!$isQ): ?>
        <span>Due date: <?= e($d['due_date'] ?: 'Upon receipt') ?></span>
      <?php endif; ?>
      <?php if (!empty($d['job_reference'])): ?><span>Job: <?= e($d['job_reference']) ?></span><?php endif; ?>
      <span>Service location: <?= e($d['job_address'] ?? '') ?></span>
    </div>
  </div>
  <table class="paper-table">
    <thead><tr><th>Description of work</th><th>Qty</th><th>Unit price</th><th>Amount (ZAR)</th></tr></thead>
    <tbody>
    <?php foreach ($items as $item): ?>
      <tr>
        <td><?= e($item['description']) ?></td>
        <td><?= number_format((float)$item['quantity'], 2) ?></td>
        <td><?= money($item['unit_price']) ?></td>
        <td><?= money($item['line_total']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="paper-total">
    <span>Subtotal</span><b><?= money($d['subtotal']) ?></b>
    <span class="grand-label">TOTAL AMOUNT <?= $isQ ? 'QUOTED' : 'DUE' ?></span><b class="grand-total"><?= money($d['total']) ?></b>
    <?php if (!$isQ && (float)$d['amount_paid'] > 0): ?>
      <span>Payments received</span><b><?= money($d['amount_paid']) ?></b>
      <span>Balance due</span><b><?= money($d['balance_due']) ?></b>
    <?php endif; ?>
  </div>
  <?php if (!$isQ): ?>
    <div class="bank-box">
      <b>BANKING DETAILS</b>
      <p>Bank: <?= e($s['bank_name']) ?> · Account name: <?= e($s['account_name']) ?> · Account number: <?= e($s['account_number']) ?></p>
      <p><?= e($s['payment_terms']) ?></p>
    </div>
  <?php endif; ?>
  <div class="paper-footer">
    <p><?= e($s['footer_text']) ?></p>
    <span>Authorised signature: ___________________________</span>
  </div>
</section>
