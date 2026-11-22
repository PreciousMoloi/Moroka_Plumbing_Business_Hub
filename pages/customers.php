<?php
defined('APP_ROOT') || exit;

$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if ($q !== '') {
    $like = '%' . strtr(mb_substr($q, 0, 100), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $s = $pdo->prepare("SELECT * FROM customers WHERE customer_name LIKE ? ESCAPE '!' OR phone LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!'
        ORDER BY customer_name");
    $s->execute([$like, $like, $like]);
    $rows = $s->fetchAll();
} else {
    $rows = $pdo->query('SELECT * FROM customers ORDER BY created_at DESC, customer_id DESC')->fetchAll();
}
?>
<div class="page-actions">
  <form method="get" action="index.php" class="search-form">
    <input type="hidden" name="page" value="customers">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, phone or email" maxlength="100">
    <button class="btn secondary small">Search</button>
    <?php if ($q !== ''): ?><a class="btn secondary small" href="index.php?page=customers">Clear</a><?php endif; ?>
  </form>
  <a class="btn primary" href="index.php?page=customer_new">＋ Add customer</a>
</div>
<section class="panel">
  <div class="table-wrap"><table>
    <thead><tr><th>Customer</th><th>Phone</th><th>Email</th><th>Address</th><th>Added</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><b><?= e($r['customer_name']) ?></b></td>
        <td><?= e($r['phone']) ?></td>
        <td><?= e($r['email']) ?></td>
        <td><?= e($r['address']) ?></td>
        <td><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td>
        <td class="actions"><a href="index.php?page=customer_edit&amp;id=<?= (int)$r['customer_id'] ?>">Edit</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!$rows): ?>
    <div class="empty"><?= $q !== '' ? 'No customers match your search.' : 'No customers have been added yet.' ?></div>
  <?php endif; ?>
</section>
