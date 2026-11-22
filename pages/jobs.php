<?php
defined('APP_ROOT') || exit;

$filter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
$filters = ['' => 'All jobs', 'open' => 'Open', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled'];
if (!isset($filters[$filter])) {
    $filter = '';
}
$sql = 'SELECT j.*, c.customer_name FROM jobs j JOIN customers c ON c.customer_id = j.customer_id';
$params = [];
if ($filter === 'open') {
    $sql .= " WHERE j.status IN ('Pending', 'In Progress')";
} elseif ($filter !== '') {
    $sql .= ' WHERE j.status = ?';
    $params[] = $filter;
}
$s = $pdo->prepare($sql . ' ORDER BY j.created_at DESC, j.job_id DESC');
$s->execute($params);
$rows = $s->fetchAll();
?>
<div class="page-actions">
  <div class="filter-tabs">
    <?php foreach ($filters as $key => $label): ?>
      <a class="<?= $key === $filter ? 'active' : '' ?>" href="index.php?page=jobs<?= $key !== '' ? '&amp;status=' . e(rawurlencode($key)) : '' ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
  <a class="btn primary" href="index.php?page=job_new">＋ Create job</a>
</div>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Reference</th><th>Customer</th><th>Description</th><th>Scheduled</th><th>Source</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><b><?= e($r['job_reference']) ?></b></td>
        <td><?= e($r['customer_name']) ?></td>
        <td><?= e($r['description']) ?></td>
        <td><?= e($r['scheduled_date'] ?: '—') ?></td>
        <td><?= e($r['source_channel']) ?></td>
        <td><span class="badge <?= badge_class($r['status']) ?>"><?= e($r['status']) ?></span></td>
        <td class="actions">
          <a href="index.php?page=job_edit&amp;id=<?= (int)$r['job_id'] ?>">Edit</a>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="job_status">
            <input type="hidden" name="job_id" value="<?= (int)$r['job_id'] ?>">
            <input type="hidden" name="filter" value="<?= e($filter) ?>">
            <select name="status" aria-label="New status for <?= e($r['job_reference']) ?>">
              <?php foreach (['Pending', 'In Progress', 'Completed', 'Cancelled'] as $st): ?>
                <option <?= selected($st, $r['status']) ?>><?= e($st) ?></option>
              <?php endforeach; ?>
            </select>
            <button class="link-btn">Update</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!$rows): ?><div class="empty">No jobs here yet.</div><?php endif; ?>
</section>
