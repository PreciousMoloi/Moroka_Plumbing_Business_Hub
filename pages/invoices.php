<?php
defined('APP_ROOT') || exit;
$rows = $pdo->query('SELECT i.*, c.customer_name FROM invoices i JOIN customers c ON c.customer_id = i.customer_id
    ORDER BY i.created_at DESC, i.invoice_id DESC')->fetchAll();
?>
<div class="page-actions">
  <p class="muted">Track issued invoices, payments and balances. Unpaid invoices past their due date are marked Overdue automatically.</p>
  <a class="btn primary" href="index.php?page=invoice_new"><?= icon('plus') ?>New invoice</a>
</div>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Customer</th><th>Issue date</th><th>Due date</th><th>Total</th><th>Balance</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><b><?= e($r['invoice_number']) ?></b></td>
        <td><?= e($r['customer_name']) ?></td>
        <td><?= e($r['issue_date']) ?></td>
        <td><?= e($r['due_date'] ?: 'Upon receipt') ?></td>
        <td><?= money($r['total']) ?></td>
        <td><b><?= money($r['balance_due']) ?></b></td>
        <td><span data-invoice="<?= e($r['invoice_number']) ?>"><?= status_badge($r['status']) ?></span></td>
        <td class="actions"><a href="index.php?page=print&amp;type=invoice&amp;id=<?= (int)$r['invoice_id'] ?>" target="_blank" rel="noopener"><?= icon('printer') ?> View / PDF</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!$rows): ?><div class="empty">No invoices created yet.</div><?php endif; ?>
</section>
