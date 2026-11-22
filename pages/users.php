<?php
defined('APP_ROOT') || exit;
$rows = $pdo->query('SELECT user_id, full_name, email, role, is_active, created_at FROM users ORDER BY created_at, user_id')->fetchAll();
$myId = (int)current_user()['user_id'];
?>
<div class="two-col">
  <section class="panel form-panel">
    <h3>Add team account</h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="user_save">
      <label>Full name<input name="full_name" value="<?= e(old('full_name')) ?>" required minlength="2" maxlength="120"></label>
      <label>Email<input type="email" name="email" value="<?= e(old('email')) ?>" required maxlength="150"></label>
      <label>Temporary password (10+ characters)<input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <label>Role
        <select name="role">
          <option value="admin" <?= selected('admin', old('role', 'admin')) ?>>Administrative staff</option>
          <option value="owner" <?= selected('owner', old('role')) ?>>Owner</option>
        </select>
      </label>
      <button class="btn primary full">Create account</button>
    </form>
  </section>

  <section class="panel">
    <h3>Team members</h3>
    <p class="muted">Deactivating an account signs that person out immediately and blocks sign-in. Their history is kept.</p>
    <div class="list-rows">
    <?php foreach ($rows as $r): $uid = (int)$r['user_id']; ?>
      <div class="list-row">
        <div>
          <b><?= e($r['full_name']) ?><?= $uid === $myId ? ' (you)' : '' ?></b>
          <small><?= e($r['email']) ?> · <?= e($r['role'] === 'owner' ? 'Owner' : 'Administrative staff') ?></small>
          <?php if ($uid !== $myId): ?>
          <div class="row-actions">
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="user_toggle">
              <input type="hidden" name="user_id" value="<?= $uid ?>">
              <input type="hidden" name="active" value="<?= $r['is_active'] ? '0' : '1' ?>">
              <button class="link-btn" data-confirm="<?= $r['is_active'] ? 'Deactivate ' . e($r['full_name']) . '? They will be signed out immediately.' : 'Reactivate ' . e($r['full_name']) . '?' ?>"><?= $r['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
            </form>
            <?php if ($r['is_active']): ?>
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="reset_link">
              <input type="hidden" name="user_id" value="<?= $uid ?>">
              <button class="link-btn">Create password reset link</button>
            </form>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <span class="badge <?= $r['is_active'] ? 'good' : 'bad' ?>"><?= $r['is_active'] ? 'Active' : 'Inactive' ?></span>
      </div>
    <?php endforeach; ?>
    </div>
  </section>
</div>
