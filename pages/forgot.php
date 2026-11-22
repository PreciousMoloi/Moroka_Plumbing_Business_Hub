<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <div class="brand auth-brand"><span class="brand-mark">MP</span><span><b>MOROKA</b><small>PLUMBING</small></span></div>
  <h1>Reset your password</h1>
  <p class="muted"><b>Staff:</b> ask the owner to create a one-time reset link for you under Team accounts.</p>
  <p class="muted"><b>Owners:</b> use the recovery code you saved when your account was set up.</p>
  <form method="post" action="index.php?page=forgot">
    <?= csrf_field() ?>
    <label>Email address<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150" autocomplete="username"></label>
    <label>Recovery code<input name="recovery_code" required maxlength="40" autocomplete="off" placeholder="XXXXX-XXXXX-XXXXX-XXXXX"></label>
    <label>New password (minimum 10 characters)<input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <button class="btn primary full">Reset password</button>
  </form>
  <p class="tiny"><a href="index.php?page=login">Back to sign in</a></p>
</div>
