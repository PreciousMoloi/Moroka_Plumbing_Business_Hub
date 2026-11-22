<?php
defined('APP_ROOT') || exit;
$s = $pdo->prepare('SELECT j.*, c.customer_name, c.phone AS customer_phone, u.full_name AS plumber_name FROM jobs j
    JOIN customers c ON c.customer_id = j.customer_id LEFT JOIN users u ON u.user_id = j.assigned_to
    WHERE j.customer_id = ? ORDER BY j.job_id DESC');
$s->execute([my_customer_id()]);
$jobs = $s->fetchAll();
$unread = unread_counts($pdo, array_column($jobs, 'job_id'));
?>
<div class="page-actions">
  <p class="muted">Every request has its own chat with your plumber and our office.</p>
  <a class="btn accent" href="index.php?page=request_new"><?= icon('plus') ?>Request a plumber</a>
</div>
<?php if (!$jobs): ?>
  <section class="panel empty-state"><?= icon('wrench') ?><h3>No requests yet</h3><a class="btn primary" href="index.php?page=request_new"><?= icon('plus') ?>Make your first request</a></section>
<?php else: ?>
  <section class="panel">
    <div class="table-wrap"><table>
      <thead><tr><th>Request</th><th>Service</th><th>Plumber</th><th>Date</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($jobs as $j): $jid = (int)$j['job_id']; ?>
        <tr>
          <td><b><?= e($j['job_reference']) ?></b><span class="cell-sub"><?= e(mb_strimwidth($j['description'], 0, 50, '…')) ?></span></td>
          <td><?= e($j['service_type'] ?: 'Plumbing job') ?> <?= urgency_badge($j['urgency']) ?></td>
          <td><?= $j['plumber_name'] ? e($j['plumber_name']) : '<span class="muted">Assigning…</span>' ?></td>
          <td><?= e(date('d M Y', strtotime((string)$j['created_at']))) ?></td>
          <td><?= status_badge($j['status']) ?></td>
          <td class="actions"><a class="btn secondary small" href="index.php?page=job_view&amp;id=<?= $jid ?>"><?= icon('message') ?>Open<?php if (!empty($unread[$jid])): ?> <span class="unread"><?= (int)$unread[$jid] ?></span><?php endif; ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
