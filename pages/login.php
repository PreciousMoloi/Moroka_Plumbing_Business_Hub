<?php
defined('APP_ROOT') || exit;
$prefill = old('email', $_SESSION['login_email'] ?? '');
unset($_SESSION['login_email']);
// Straight after creating an account, the page is only for logging in: no "create account" shortcut.
$justRegistered = !empty($_SESSION['just_registered']);
?>
<div class="auth-card">
  <span class="eyebrow"><?= $justRegistered ? 'Account created' : 'Welcome back' ?></span>
  <h1><?= $justRegistered ? 'Log in to your new account' : 'Log in to Moroka Plumbing' ?></h1>
  <p class="muted"><?= $justRegistered ? 'Enter the email address and password you just chose.' : 'Customers, plumbers and office staff all log in here.' ?></p>
  <form method="post" action="index.php?page=login">
    <?= csrf_field() ?>
    <label>Email address<input type="email" name="email" value="<?= e($prefill) ?>" required maxlength="150" autocomplete="username" <?= $prefill === '' ? 'autofocus' : '' ?>></label>
    <label>Password<input type="password" name="password" required maxlength="200" autocomplete="current-password" <?= $prefill !== '' ? 'autofocus' : '' ?>></label>
    <button class="btn primary full"><?= icon('lock') ?>Log in</button>
  </form>
  <p class="tiny right mt"><a href="index.php?page=forgot">Forgot your password?</a></p>
  <?php if (!$justRegistered): ?>
    <div class="divider">New to Moroka Plumbing?</div>
    <a class="btn secondary full" href="index.php?page=register"><?= icon('user-plus') ?>Create a customer account</a>
  <?php endif; ?>
</div>
