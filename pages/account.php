<?php
defined('APP_ROOT') || exit;
$me = current_user();
$s = $pdo->prepare('SELECT recovery_hash FROM users WHERE user_id = ?');
$s->execute([$me['user_id']]);
$hasRecovery = !empty($s->fetchColumn());
?>
<div class="two-col">
  <section class="panel form-panel">
    <h3>Change password</h3>
    <p class="muted">Signed in as <?= e($me['email']) ?> (<?= e(ucfirst($me['role'])) ?>). Changing your password signs out your other devices.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="account_password">
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <label>New password (minimum 10 characters)<input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <label>Confirm new password<input type="password" name="password_confirm" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <button class="btn primary full">Change password</button>
    </form>
  </section>

  <?php if ($me['role'] === 'owner'): ?>
  <section class="panel form-panel">
    <h3>Recovery code</h3>
    <p class="muted">If you forget your password, your recovery code lets you set a new one from the sign-in page.
      <?= $hasRecovery ? 'You have a recovery code. Creating a new one cancels the old one.' : '<b>You do not have a recovery code yet. Create one now.</b>' ?></p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recovery_regenerate">
      <label>Current password<input type="password" name="current_password" required maxlength="200" autocomplete="current-password"></label>
      <button class="btn secondary full"><?= $hasRecovery ? 'Create a new recovery code' : 'Create my recovery code' ?></button>
    </form>
  </section>
  <?php else: ?>
  <section class="panel">
    <h3>Forgot your password?</h3>
    <p class="muted">Ask the owner to create a one-time reset link for you under Team accounts.</p>
  </section>
  <?php endif; ?>
</div>
