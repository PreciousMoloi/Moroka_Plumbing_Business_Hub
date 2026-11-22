<?php
defined('APP_ROOT') || exit;
$cid = my_customer_id();
$inv = $pdo->prepare("SELECT * FROM invoices WHERE customer_id = ? AND status NOT IN ('Draft', 'Cancelled') ORDER BY invoice_id DESC");
$inv->execute([$cid]);
$invoices = $inv->fetchAll();
$pending = pending_submissions($pdo, $cid);
$q = $pdo->prepare("SELECT * FROM quotations WHERE customer_id = ? AND status <> 'Draft' ORDER BY quotation_id DESC");
$q->execute([$cid]);
$quotes = $q->fetchAll();
$sub = $pdo->prepare('SELECT ps.*, i.invoice_number FROM payment_submissions ps JOIN invoices i ON i.invoice_id = ps.invoice_id
    WHERE ps.customer_id = ? ORDER BY ps.submission_id DESC LIMIT 20');
$sub->execute([$cid]);
$submissions = $sub->fetchAll();
?>
<section class="panel">
  <div class="panel-head"><div><h3><?= icon('receipt') ?>Your invoices</h3><p>After paying by EFT, upload your proof of payment. The invoice shows "Awaiting verification" until we confirm it.</p></div></div>
  <?php if (!$invoices): ?>
    <div class="empty"><?= icon('receipt') ?>You have no invoices yet.</div>
  <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th>Invoice</th><th>Issued</th><th>Due</th><th>Total</th><th>Balance</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($invoices as $i): $st = customer_invoice_status($i, $pending); ?>
        <tr>
          <td><b><?= e($i['invoice_number']) ?></b></td>
          <td><?= e($i['issue_date']) ?></td>
          <td><?= e($i['due_date'] ?: 'Upon receipt') ?></td>
          <td><?= money($i['total']) ?></td>
          <td><b><?= money($i['balance_due']) ?></b></td>
          <td><span data-invoice="<?= e($i['invoice_number']) ?>"><?= status_badge($st) ?></span></td>
          <td class="actions">
            <a href="index.php?page=print&amp;type=invoice&amp;id=<?= (int)$i['invoice_id'] ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View</a>
            <?php if ((float)$i['balance_due'] > 0 && $st !== 'Awaiting verification'): ?>
              <a class="btn primary small" href="index.php?page=pay&amp;invoice=<?= (int)$i['invoice_id'] ?>"><?= icon('upload') ?>Send proof</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>

<div class="two-col">
  <section class="panel">
    <h3><?= icon('upload') ?>Proofs of payment you sent</h3>
    <?php if (!$submissions): ?>
      <div class="empty"><?= icon('upload') ?>Nothing sent yet.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($submissions as $s): ?>
        <div class="list-row">
          <div>
            <b><?= e($s['invoice_number']) ?> · <?= money($s['amount']) ?></b>
            <small><?= e($s['payment_date']) ?> · <?= e($s['payment_method']) ?> · <a href="index.php?page=submission_proof&amp;id=<?= (int)$s['submission_id'] ?>" target="_blank" rel="noopener">View file</a></small>
            <?php if ($s['status'] === 'Rejected' && $s['review_note']): ?><small class="badge bad"><?= icon('info') ?><?= e($s['review_note']) ?></small><?php endif; ?>
          </div>
          <div class="right"><?= status_badge($s['status'] === 'Pending' ? 'Awaiting verification' : $s['status']) ?></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <section class="panel">
    <h3><?= icon('file-text') ?>Your quotations</h3>
    <?php if (!$quotes): ?>
      <div class="empty"><?= icon('file-text') ?>No quotations yet.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($quotes as $qt): ?>
        <div class="list-row">
          <div><b><?= e($qt['quotation_number']) ?></b><small><?= e($qt['issue_date']) ?> · <?= money($qt['total']) ?></small></div>
          <div class="right"><?= status_badge($qt['status']) ?><a href="index.php?page=print&amp;type=quotation&amp;id=<?= (int)$qt['quotation_id'] ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View</a></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
