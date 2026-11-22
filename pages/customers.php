<?php
defined('APP_ROOT') || exit;

$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$sql = "SELECT c.*, u.user_id AS portal_user, u.is_active AS portal_active FROM customers c
    LEFT JOIN users u ON u.customer_id = c.customer_id AND u.role = 'customer'";
if ($q !== '') {
    $like = '%' . strtr(mb_substr($q, 0, 100), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $s = $pdo->prepare($sql . " WHERE c.customer_name LIKE ? ESCAPE '!' OR c.phone LIKE ? ESCAPE '!' OR c.email LIKE ? ESCAPE '!'
        ORDER BY c.customer_name");
    $s->execute([$like, $like, $like]);
    $rows = $s->fetchAll();
} else {
    $rows = $pdo->query($sql . ' ORDER BY c.created_at DESC, c.customer_id DESC')->fetchAll();
}
?>
<div class="page-actions">
  <form method="get" action="index.php" class="search-form" role="search">
    <input type="hidden" name="page" value="customers">
    <span class="field"><?= icon('search') ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, phone or email" maxlength="100" aria-label="Search customers"></span>
    <button class="btn secondary small">Search</button>
    <?php if ($q !== ''): ?><a class="btn secondary small" href="index.php?page=customers"><?= icon('x') ?>Clear</a><?php endif; ?>
  </form>
  <a class="btn primary" href="index.php?page=customer_new"><?= icon('user-plus') ?>Add customer</a>
</div>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Customer</th><th>Phone</th><th>Email</th><th>Address</th><th>Portal</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><b><?= e($r['customer_name']) ?></b><span class="cell-sub">Added <?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></span></td>
        <td><?= e($r['phone']) ?></td>
        <td><?= e($r['email']) ?></td>
        <td><?= e($r['address']) ?></td>
        <td><?= $r['portal_user'] ? status_badge((int)$r['portal_active'] === 1 ? 'Active' : 'Inactive') : '<span class="muted">Not invited</span>' ?></td>
        <td class="actions"><a href="index.php?page=customer_edit&amp;id=<?= (int)$r['customer_id'] ?>"><?= icon('edit') ?> Edit</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon('users') ?><?= $q !== '' ? 'No customers match your search.' : 'No customers have been added yet.' ?></div>
  <?php endif; ?>
</section>
