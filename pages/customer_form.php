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
  <h3><?= icon($editing ? 'edit' : 'user-plus') ?><?= $editing ? 'Edit ' . e($c['customer_name']) : 'Customer details' ?></h3>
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
      <button class="btn primary"><?= icon('check') ?><?= $editing ? 'Save changes' : 'Save customer' ?></button>
    </div>
  </form>
</section>
<?php if ($editing):
    $pu = $pdo->prepare("SELECT * FROM users WHERE customer_id = ? AND role = 'customer'");
    $pu->execute([(int)$c['customer_id']]);
    $portal = $pu->fetch();
    ?>
<section class="panel form-panel">
  <h3><?= icon('link') ?>Customer portal access</h3>
  <div class="portal-box">
    <span class="q-icon"><?= icon('user') ?></span>
    <div>
      <?php if (!$portal): ?>
        <b>No portal account yet</b><small class="cell-sub">Create a secure login link so this customer can request jobs, chat and upload proof of payment. Their email address becomes their login name.</small>
      <?php else: ?>
        <b><?= e($portal['email']) ?></b> <?= status_badge((int)$portal['is_active'] === 1 ? 'Active' : 'Inactive') ?>
        <small class="cell-sub">A new link lets the customer choose a new password (for example if they forgot it).</small>
      <?php endif; ?>
    </div>
    <div class="button-row">
      <?php if (!$portal || (int)$portal['is_active'] === 1): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="portal_invite"><input type="hidden" name="customer_id" value="<?= (int)$c['customer_id'] ?>">
          <button class="btn primary small"><?= icon('link') ?><?= $portal ? 'Create new login link' : 'Create portal account' ?></button></form>
      <?php endif; ?>
      <?php if ($portal): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="portal_toggle"><input type="hidden" name="customer_id" value="<?= (int)$c['customer_id'] ?>">
          <input type="hidden" name="active" value="<?= (int)$portal['is_active'] === 1 ? '0' : '1' ?>">
          <button class="btn <?= (int)$portal['is_active'] === 1 ? 'danger' : 'secondary' ?> small" <?= (int)$portal['is_active'] === 1 ? 'data-confirm="Switch off portal access? The customer will be logged out."' : '' ?>><?= icon('power') ?><?= (int)$portal['is_active'] === 1 ? 'Switch off access' : 'Switch on access' ?></button></form>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>
