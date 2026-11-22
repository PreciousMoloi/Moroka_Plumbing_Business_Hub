<?php
defined('APP_ROOT') || exit;

$isPlumber = role() === 'plumber';
$filter = is_string($_GET['status'] ?? null) ? $_GET['status'] : ($isPlumber ? 'open' : '');
$filters = ['' => 'All jobs', 'open' => 'Open', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled'];
if (!$isPlumber) {
    $filters = ['' => 'All jobs', 'open' => 'Open', 'unassigned' => 'Unassigned', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled'];
}
if (!isset($filters[$filter])) {
    $filter = '';
}
$where = [];
$params = [];
if ($isPlumber) {
    $where[] = 'j.assigned_to = ?';
    $params[] = current_user()['user_id'];
}
if ($filter === 'open') {
    $where[] = "j.status IN ('Pending', 'In Progress')";
} elseif ($filter === 'unassigned') {
    $where[] = "j.assigned_to IS NULL AND j.status IN ('Pending', 'In Progress')";
} elseif ($filter !== '') {
    $where[] = 'j.status = ?';
    $params[] = $filter;
}
$s = $pdo->prepare('SELECT j.*, c.customer_name, c.phone AS customer_phone, u.full_name AS plumber_name FROM jobs j
    JOIN customers c ON c.customer_id = j.customer_id LEFT JOIN users u ON u.user_id = j.assigned_to'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY j.created_at DESC, j.job_id DESC');
$s->execute($params);
$rows = $s->fetchAll();
$unread = unread_counts($pdo, array_column($rows, 'job_id'));
?>
<div class="page-actions">
  <div class="filter-tabs">
    <?php foreach ($filters as $key => $label): ?>
      <a class="<?= $key === $filter ? 'active' : '' ?>" href="index.php?page=jobs&amp;status=<?= e(rawurlencode($key)) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
  <?php if (!$isPlumber): ?><a class="btn primary" href="index.php?page=job_new"><?= icon('plus') ?>Create job</a><?php endif; ?>
</div>

<?php if ($isPlumber): ?>
  <?php if (!$rows): ?>
    <section class="panel empty-state"><?= icon('check-circle') ?><h3>No jobs here</h3></section>
  <?php else: ?>
    <div class="job-cards"><?php foreach ($rows as $j) { require __DIR__ . '/_job_card.php'; } ?></div>
  <?php endif; ?>
<?php else: ?>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Reference</th><th>Customer</th><th>Job</th><th>Plumber</th><th>Scheduled</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $jid = (int)$r['job_id']; ?>
      <tr>
        <td><a href="index.php?page=job_view&amp;id=<?= $jid ?>"><b><?= e($r['job_reference']) ?></b></a><span class="cell-sub"><?= e($r['source_channel']) ?></span></td>
        <td><?= e($r['customer_name']) ?></td>
        <td><?= e($r['service_type'] ? $r['service_type'] . ': ' : '') ?><?= e(mb_strimwidth($r['description'], 0, 60, '…')) ?> <?= urgency_badge($r['urgency']) ?></td>
        <td><?= $r['plumber_name'] ? e($r['plumber_name']) : '<span class="badge warn">Unassigned</span>' ?></td>
        <td><?= e($r['scheduled_date'] ?: '—') ?></td>
        <td><?= status_badge($r['status']) ?></td>
        <td class="actions">
          <a href="index.php?page=job_view&amp;id=<?= $jid ?>" title="Open job and chat"><?= icon('message') ?><?php if (!empty($unread[$jid])): ?> <span class="unread"><?= (int)$unread[$jid] ?></span><?php endif; ?></a>
          <a href="index.php?page=job_edit&amp;id=<?= $jid ?>"><?= icon('edit') ?> Edit</a>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="job_status">
            <input type="hidden" name="job_id" value="<?= $jid ?>">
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
  <?php if (!$rows): ?><div class="empty"><?= icon('wrench') ?>No jobs here yet.</div><?php endif; ?>
</section>
<?php endif; ?>
