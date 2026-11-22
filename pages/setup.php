<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <span class="eyebrow">First-time setup</span>
  <h1>Create the owner account</h1>
  <p class="muted">This one-time step creates the first owner account. Staff accounts use the business email domain.</p>
  <form method="post" action="index.php?page=setup">
    <?= csrf_field() ?>
    <label>Full name<input name="full_name" value="<?= e(old('full_name')) ?>" required maxlength="120"></label>
    <label>Business email address
      <span class="input-group"><input name="email_local" value="<?= e(old('email_local')) ?>" required maxlength="64" placeholder="firstname" autocomplete="username"><span>@<?= e(staff_domain($config)) ?></span></span>
    </label>
    <label>Password <span class="hint">(at least 10 characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <button class="btn primary full"><?= icon('shield') ?>Create secure owner account</button>
  </form>
</div>
