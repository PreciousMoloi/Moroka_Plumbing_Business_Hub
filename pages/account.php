<?php
defined('APP_ROOT') || exit;
$me = current_user();
$s = $pdo->prepare('SELECT * FROM users WHERE user_id = ?');
$s->execute([$me['user_id']]);
$row = $s->fetch();
$isCustomer = $me['role'] === 'customer';
$customer = null;
if ($isCustomer) {
    $c = $pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
    $c->execute([my_customer_id()]);
    $customer = $c->fetch() ?: null;
}
$domain = staff_domain($config);
$emailLocal = strstr((string)$row['email'], '@', true) ?: '';
$action = post_str('action');
// After an error, only the form that was sent keeps what was typed.
$keep = fn(string $form, string $field, $default) => $action === $form ? old($field, $default) : (string)($default ?? '');
?>
<div class="two-col">
  <section class="panel form-panel">
    <h3><?= icon('user') ?><?= $isCustomer ? 'Your details' : 'Contact details' ?></h3>
    <p class="muted"><?= $isCustomer ? 'These appear on your requests, quotations and invoices.' : e(role_label($me['role'])) . '. Your phone number is shown to customers on the jobs you work on.' ?></p>
    <form method="post">
      <?= csrf_field() ?>
      <?php if ($isCustomer && $customer): ?>
        <input type="hidden" name="action" value="profile_save">
        <label>Full name<input name="full_name" value="<?= e($keep('profile_save', 'full_name', $customer['customer_name'])) ?>" required minlength="2" maxlength="120"></label>
        <label>Phone number<input type="tel" name="phone" value="<?= e($keep('profile_save', 'phone', $customer['phone'])) ?>" required maxlength="30"></label>
        <label>Address<textarea name="address" rows="2" required minlength="5" maxlength="500"><?= e($keep('profile_save', 'address', $customer['address'])) ?></textarea></label>
      <?php else: ?>
        <input type="hidden" name="action" value="contact_save">
        <label>Phone number<input type="tel" name="phone" value="<?= e($keep('contact_save', 'phone', $row['phone'])) ?>" maxlength="30" placeholder="e.g. 071 000 0000"></label>
      <?php endif; ?>
      <button class="btn primary full"><?= icon('check') ?>Save details</button>
    </form>
  </section>

  <section class="panel form-panel">
    <h3><?= icon('mail') ?>Email address</h3>
    <p class="muted">You log in with <b><?= e($row['email']) ?></b>. Enter your password to change it.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="email_change">
      <?php if ($isCustomer): ?>
        <label>New email address<input type="email" name="email" value="<?= e($keep('email_change', 'email', '')) ?>" required maxlength="150" autocomplete="email"></label>
      <?php else: ?>
        <label>New business email
          <span class="input-group"><input name="email_local" value="<?= e($keep('email_change', 'email_local', $emailLocal)) ?>" required maxlength="64" autocomplete="off"><span>@<?= e($domain) ?></span></span>
        </label>
      <?php endif; ?>
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <button class="btn secondary full"><?= icon('mail') ?>Change email address</button>
    </form>
  </section>

  <section class="panel form-panel">
    <h3><?= icon('lock') ?>Change password</h3>
    <p class="muted">Changing your password logs out your other devices.</p>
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
      <?= !empty($row['recovery_hash']) ? 'You have a recovery code. Creating a new one cancels the old one.' : '<b>You do not have a recovery code yet. Create one now.</b>' ?></p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recovery_regenerate">
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <button class="btn secondary full"><?= icon('refresh') ?><?= !empty($row['recovery_hash']) ? 'Create a new recovery code' : 'Create my recovery code' ?></button>
    </form>
  </section>
  <?php else: ?>
  <section class="panel">
    <h3><?= icon('info') ?>Forgot your password?</h3>
    <p class="muted"><?= $isCustomer ? 'Contact Moroka Plumbing and we will send you a secure one-time link to set a new password.' : 'Ask the owner to create a one-time reset link for you under Team accounts.' ?></p>
  </section>
  <?php endif; ?>
</div>
