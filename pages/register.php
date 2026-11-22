<?php defined('APP_ROOT') || exit; ?>
<div class="auth-card">
  <span class="eyebrow">Customer account</span>
  <h1>Create your account</h1>
  <p class="muted">Request a plumber, chat with your technician and send proof of payment online.</p>
  <form method="post" action="index.php?page=register">
    <?= csrf_field() ?>
    <label>Full name<input name="full_name" value="<?= e(old('full_name')) ?>" required minlength="2" maxlength="120" autocomplete="name"></label>
    <label>Email address<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150" autocomplete="email"></label>
    <label>Phone number<input type="tel" name="phone" value="<?= e(old('phone')) ?>" required maxlength="30" autocomplete="tel" placeholder="e.g. 082 000 0000"></label>
    <label>Street address<textarea name="address" rows="2" required minlength="5" maxlength="500" autocomplete="street-address"><?= e(old('address')) ?></textarea></label>
    <label>Password <span class="hint">(at least 10 characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
    <label class="check"><input type="checkbox" name="consent" value="1" required <?= old('consent') === '1' ? 'checked' : '' ?>>
      <span>I agree that Moroka Plumbing may use my details to provide quotes, services and invoices.</span></label>
    <button class="btn primary full"><?= icon('user-plus') ?>Create my account</button>
  </form>
  <p class="switch">Already have an account? <a href="index.php?page=login">Log in</a></p>
</div>
