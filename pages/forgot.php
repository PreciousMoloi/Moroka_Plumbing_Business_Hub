<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <span class="eyebrow">Account recovery</span>
  <h1>Reset your password</h1>
  <div class="alert info"><?= icon('info') ?><span><b>Customers and staff:</b> contact Moroka Plumbing and we will send you a secure one-time reset link.</span></div>
  <p class="muted"><b>Owners</b> can reset their password here with the recovery code saved during setup.</p>
  <form method="post" action="index.php?page=forgot">
    <?= csrf_field() ?>
    <label>Email address<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150" autocomplete="username"></label>
    <label>Recovery code<input name="recovery_code" required maxlength="40" autocomplete="off" placeholder="XXXXX-XXXXX-XXXXX-XXXXX"></label>
    <label>New password <span class="hint">(at least 10 characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <button class="btn primary full"><?= icon('key') ?>Reset password</button>
  </form>
  <p class="switch"><a href="index.php?page=login"><?= icon('arrow-left') ?> Back to log in</a></p>
</div>
