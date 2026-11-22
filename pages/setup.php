<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <div class="brand auth-brand"><span class="brand-mark">MP</span><span><b>MOROKA</b><small>PLUMBING</small></span></div>
  <h1>Create owner account</h1>
  <p class="muted">This one-time step creates the first owner account. Use a strong, unique password.</p>
  <form method="post" action="index.php?page=setup">
    <?= csrf_field() ?>
    <label>Full name<input name="full_name" value="<?= e(old('full_name')) ?>" required maxlength="120"></label>
    <label>Email address<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150"></label>
    <label>Password (minimum 10 characters)<input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <button class="btn primary full">Create secure owner account</button>
  </form>
</div>
