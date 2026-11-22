<?php
defined('APP_ROOT') || exit;
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$reset = find_reset_token($pdo, $token);
?>
<div class="auth-card">
  <span class="eyebrow">Secure link</span>
  <h1>Choose a new password</h1>
  <?php if (!$reset): ?>
    <?php if (empty($error)): ?>
      <div class="alert error"><?= icon('alert') ?><span>This reset link is invalid, has already been used, or has expired. Ask Moroka Plumbing for a new one.</span></div>
    <?php endif; ?>
    <p class="switch"><a href="index.php?page=login"><?= icon('arrow-left') ?> Back to log in</a></p>
  <?php else: ?>
    <p class="muted">Setting a new password for <b><?= e($reset['full_name']) ?></b> (<?= e($reset['email']) ?>).</p>
    <form method="post" action="index.php?page=reset&amp;token=<?= e($token) ?>">
      <?= csrf_field() ?>
      <label>New password <span class="hint">(at least 10 characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <button class="btn primary full"><?= icon('check') ?>Save new password</button>
    </form>
  <?php endif; ?>
</div>
