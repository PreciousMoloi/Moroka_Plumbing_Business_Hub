<?php
defined('APP_ROOT') || exit;
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$reset = find_reset_token($pdo, $token);
?>
<div class="auth-card">
  <div class="brand auth-brand"><span class="brand-mark">MP</span><span><b>MOROKA</b><small>PLUMBING</small></span></div>
  <h1>Choose a new password</h1>
  <?php if (!$reset): ?>
    <?php if (empty($error)): ?>
      <div class="alert error">This reset link is invalid, has already been used, or has expired. Ask the owner for a new one.</div>
    <?php endif; ?>
    <p class="tiny"><a href="index.php?page=login">Back to sign in</a></p>
  <?php else: ?>
    <p class="muted">Setting a new password for <b><?= e($reset['full_name']) ?></b> (<?= e($reset['email']) ?>).</p>
    <form method="post" action="index.php?page=reset&amp;token=<?= e($token) ?>">
      <?= csrf_field() ?>
      <label>New password (minimum 10 characters)<input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <button class="btn primary full">Save new password</button>
    </form>
  <?php endif; ?>
</div>
