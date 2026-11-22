<?php
defined('APP_ROOT') || exit;

$editing = $page === 'customer_edit';
$c = ['customer_id' => '', 'customer_name' => '', 'phone' => '', 'email' => '', 'address' => '', 'notes' => ''];
if ($editing) {
    $s = $pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    $found = $s->fetch();
    if (!$found) {
        echo '<section class="panel"><h3>Customer not found</h3><a href="index.php?page=customers">Back to customers</a></section>';
        return;
    }
    $c = $found;
}
?>
<section class="panel form-panel">
  <h3><?= $editing ? 'Edit ' . e($c['customer_name']) : 'Customer details' ?></h3>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="customer_save">
    <input type="hidden" name="customer_id" value="<?= e($c['customer_id']) ?>">
    <div class="form-grid">
      <label class="span-2">Customer / company name<input name="customer_name" value="<?= e(old('customer_name', $c['customer_name'])) ?>" required minlength="2" maxlength="150"></label>
      <label>Phone number<input name="phone" type="tel" value="<?= e(old('phone', $c['phone'])) ?>" maxlength="30"></label>
      <label>Email address<input type="email" name="email" value="<?= e(old('email', $c['email'])) ?>" maxlength="150"></label>
      <label class="span-2">Address<textarea name="address" rows="2" maxlength="500"><?= e(old('address', $c['address'])) ?></textarea></label>
      <label class="span-2">Internal notes<textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes', $c['notes'])) ?></textarea></label>
    </div>
    <p class="tiny">Use made-up test data only. Do not enter real customers' personal details in the demo.</p>
    <div class="form-actions">
      <a class="btn secondary" href="index.php?page=customers">Cancel</a>
      <button class="btn primary"><?= $editing ? 'Save changes' : 'Save customer' ?></button>
    </div>
  </form>
</section>
