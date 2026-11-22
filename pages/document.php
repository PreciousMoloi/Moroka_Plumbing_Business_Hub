<?php
defined('APP_ROOT') || exit;
// Variables from document_html(): $d (document row), $items, $s (settings), $isQ
$number = $d[$isQ ? 'quotation_number' : 'invoice_number'];
?>
<section class="paper">
  <div class="paper-head">
    <div class="paper-brand">
      <?= brand_mark('lg') ?>
      <div>
        <h1><?= e(mb_strtoupper((string)$s['business_name'])) ?></h1>
        <p class="tagline"><?= e($s['tagline']) ?></p>
        <?php if (!empty($s['business_address'])): ?><p><?= nl2br(e($s['business_address'])) ?></p><?php endif; ?>
        <p><?= e($s['contact_phone']) ?><?= $s['business_email'] ? ' · ' . e($s['business_email']) : '' ?></p>
      </div>
    </div>
    <div class="doc-label"><strong><?= $isQ ? 'QUOTATION' : 'INVOICE' ?></strong><small><?= e($number) ?></small></div>
  </div>

  <div class="paper-meta">
    <div>
      <small>BILL TO / SERVICE LOCATION</small>
      <b><?= e($d['customer_name']) ?></b>
      <?php if (!empty($d['customer_address'])): ?><span><?= e($d['customer_address']) ?></span><?php endif; ?>
      <?php if (!empty($d['job_address']) && $d['job_address'] !== $d['customer_address']): ?><span>Service at: <?= e($d['job_address']) ?></span><?php endif; ?>
      <?php if (!empty($d['phone'])): ?><span><?= e($d['phone']) ?></span><?php endif; ?>
    </div>
    <div>
      <small><?= $isQ ? 'QUOTATION' : 'INVOICE' ?> DETAILS</small>
      <span><?= $isQ ? 'Quotation' : 'Invoice' ?> date: <?= e(date('d F Y', strtotime((string)$d['issue_date']))) ?></span>
      <?php if ($isQ): ?>
        <span>Valid until: <?= e($d['valid_until'] ? date('d F Y', strtotime((string)$d['valid_until'])) : '30 days from issue') ?></span>
      <?php else: ?>
        <span>Payment terms: <?= e($d['due_date'] ? 'Due ' . date('d F Y', strtotime((string)$d['due_date'])) : 'Due upon receipt') ?></span>
      <?php endif; ?>
      <?php if (!empty($d['job_reference'])): ?><span>Job reference: <?= e($d['job_reference']) ?></span><?php endif; ?>
    </div>
  </div>

  <p class="paper-section">DESCRIPTION OF WORK</p>
  <table class="paper-table">
    <thead><tr><th>Item</th><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $n => $item): ?>
      <tr>
        <td class="item-no"><?= str_pad((string)($n + 1), 2, '0', STR_PAD_LEFT) ?></td>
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
    <?php if (!$isQ && (float)$d['amount_paid'] > 0): ?>
      <span>Payments received</span><b><?= money($d['amount_paid']) ?></b>
    <?php endif; ?>
    <span class="grand-label">TOTAL AMOUNT <?= $isQ ? 'QUOTED' : 'DUE' ?></span>
    <span class="grand-total"><?= money($isQ ? $d['total'] : ((float)$d['amount_paid'] > 0 ? $d['balance_due'] : $d['total'])) ?></span>
  </div>

  <?php if (!$isQ): ?>
    <div class="bank-box">
      <div class="bank-title">BANKING DETAILS</div>
      <div class="bank-grid">
        <div><small>BANK</small><b><?= e($s['bank_name']) ?></b></div>
        <div><small>ACCOUNT NAME</small><b><?= e($s['account_name']) ?></b></div>
        <div><small>ACCOUNT NUMBER</small><b><?= e($s['account_number']) ?></b></div>
      </div>
      <p><b>Payment terms:</b> <?= e($s['payment_terms']) ?></p>
    </div>
  <?php endif; ?>

  <?php if (!empty($d['notes'])): ?><p class="tiny mt"><?= nl2br(e($d['notes'])) ?></p><?php endif; ?>

  <div class="paper-footer">
    <p><?= e($s['footer_text']) ?></p>
    <span>Authorised signature: ___________________________</span>
  </div>
</section>
