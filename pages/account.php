<?php
defined('APP_ROOT') || exit;
$me = current_user();
$s = $pdo->prepare('SELECT recovery_hash FROM users WHERE user_id = ?');
$s->execute([$me['user_id']]);
$hasRecovery = !empty($s->fetchColumn());
$customer = null;
if ($me['role'] === 'customer') {
    $c = $pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
    $c->execute([my_customer_id()]);
    $customer = $c->fetch() ?: null;
}
?>
<div class="two-col">
  <?php if ($customer): ?>
  <section class="panel form-panel">
    <h3><?= icon('user') ?>Your details</h3>
    <p class="muted">Logged in as <?= e($me['email']) ?>. These details appear on your requests and invoices.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="profile_save">
      <label>Full name<input name="full_name" value="<?= e(old('full_name', $customer['customer_name'])) ?>" required minlength="2" maxlength="120"></label>
      <label>Phone number<input type="tel" name="phone" value="<?= e(old('phone', $customer['phone'])) ?>" required maxlength="30"></label>
      <label>Address<textarea name="address" rows="2" required minlength="5" maxlength="500"><?= e(old('address', $customer['address'])) ?></textarea></label>
      <button class="btn primary full"><?= icon('check') ?>Save my details</button>
    </form>
  </section>
  <?php endif; ?>

  <section class="panel form-panel">
    <h3><?= icon('lock') ?>Change password</h3>
    <p class="muted"><?php if (!$customer): ?>Logged in as <?= e($me['email']) ?> (<?= e(role_label($me['role'])) ?>). <?php endif; ?>Changing your password logs out your other devices.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="account_password">
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <label>New password <span class="hint">(at least 10 characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <button class="btn primary full"><?= icon('key') ?>Change password</button>
    </form>
  </section>

  <?php if ($me['role'] === 'owner'): ?>
  <section class="panel form-panel">
    <h3><?= icon('shield') ?>Recovery code</h3>
    <p class="muted">If you forget your password, your recovery code lets you set a new one from the login page.
      <?= $hasRecovery ? 'You have a recovery code. Creating a new one cancels the old one.' : '<b>You do not have a recovery code yet. Create one now.</b>' ?></p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recovery_regenerate">
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <button class="btn secondary full"><?= icon('refresh') ?><?= $hasRecovery ? 'Create a new recovery code' : 'Create my recovery code' ?></button>
    </form>
  </section>
  <?php elseif (!$customer): ?>
  <section class="panel">
    <h3><?= icon('info') ?>Forgot your password?</h3>
    <p class="muted">Ask the owner to create a one-time reset link for you under Team accounts.</p>
  </section>
  <?php endif; ?>
</div>
