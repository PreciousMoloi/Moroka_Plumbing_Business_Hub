<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <div class="brand auth-brand"><span class="brand-mark">MP</span><span><b>MOROKA</b><small>PLUMBING</small></span></div>
  <span class="eyebrow">BUSINESS MANAGEMENT</span>
  <h1>Sign in to your workspace</h1>
  <p class="muted">Manage jobs, quotations, invoices and payments in one place.</p>
  <form method="post" action="index.php?page=login">
    <?= csrf_field() ?>
    <label>Email address<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150" autocomplete="username"></label>
    <label>Password<input type="password" name="password" required maxlength="200" autocomplete="current-password"></label>
    <button class="btn primary full">Sign in</button>
  </form>
  <p class="tiny">Forgot your password? <a href="index.php?page=forgot">Reset it</a></p>
</div>
