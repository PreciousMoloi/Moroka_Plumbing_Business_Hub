<?php
defined('APP_ROOT') || exit;
$rows = $pdo->query('SELECT q.*, c.customer_name FROM quotations q JOIN customers c ON c.customer_id = q.customer_id
    ORDER BY q.created_at DESC, q.quotation_id DESC')->fetchAll();
?>
<div class="page-actions">
  <p class="muted">Create and manage customer quotations.</p>
  <a class="btn primary" href="index.php?page=quote_new">＋ New quotation</a>
</div>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Reference</th><th>Customer</th><th>Issue date</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><b><?= e($r['quotation_number']) ?></b></td>
        <td><?= e($r['customer_name']) ?></td>
        <td><?= e($r['issue_date']) ?></td>
        <td><?= money($r['total']) ?></td>
        <td><span class="badge <?= badge_class($r['status']) ?>"><?= e($r['status']) ?></span></td>
        <td class="actions">
          <a href="index.php?page=print&amp;type=quotation&amp;id=<?= (int)$r['quotation_id'] ?>" target="_blank" rel="noopener">View / PDF</a>
          <?php if ($r['status'] !== 'Converted'): ?>
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="quote_status">
              <input type="hidden" name="quotation_id" value="<?= (int)$r['quotation_id'] ?>">
              <select name="status" aria-label="Quotation status">
                <?php foreach (['Sent', 'Accepted', 'Rejected', 'Expired'] as $st): ?>
                  <option <?= selected($st, $r['status']) ?>><?= e($st) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="link-btn">Update</button>
            </form>
            <?php if ($r['status'] === 'Accepted'): ?>
              <form method="post" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="convert_quote">
                <input type="hidden" name="quotation_id" value="<?= (int)$r['quotation_id'] ?>">
                <button class="link-btn">Convert to invoice</button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!$rows): ?><div class="empty">No quotations created yet.</div><?php endif; ?>
</section>
