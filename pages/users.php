<?php
defined('APP_ROOT') || exit;
$rows = $pdo->query("SELECT u.user_id, u.full_name, u.email, u.role, u.phone, u.is_active,
    (SELECT COUNT(*) FROM jobs j WHERE j.assigned_to = u.user_id AND j.status IN ('Pending', 'In Progress')) AS open_jobs
    FROM users u WHERE u.role <> 'customer' ORDER BY CASE u.role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END, u.full_name")->fetchAll();
$myId = (int)current_user()['user_id'];
$domain = staff_domain($config);
?>
<div class="two-col">
  <section class="panel form-panel">
    <h3><?= icon('user-plus') ?>Add a team member</h3>
    <p class="muted">Staff log in with a business address ending in <b>@<?= e($domain) ?></b>.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="user_save">
      <label>Full name<input name="full_name" value="<?= e(old('full_name')) ?>" required minlength="2" maxlength="120" data-email-source></label>
      <label>Business email
        <span class="input-group"><input name="email_local" value="<?= e(old('email_local')) ?>" required maxlength="64" placeholder="firstname.lastname" data-email-target autocomplete="off"><span>@<?= e($domain) ?></span></span>
      </label>
      <label>Role
        <select name="role">
          <option value="plumber" <?= selected('plumber', old('role', 'plumber')) ?>>Plumber (sees only their own jobs)</option>
          <option value="admin" <?= selected('admin', old('role')) ?>>Office administrator</option>
          <option value="owner" <?= selected('owner', old('role')) ?>>Owner (full access)</option>
        </select>
      </label>
      <label>Mobile number <span class="hint">(shown to customers on their jobs)</span><input type="tel" name="phone" value="<?= e(old('phone')) ?>" maxlength="30"></label>
      <label>Temporary password <span class="hint">(10+ characters)</span><input type="password" name="password" minlength="10" maxlength="200" required autocomplete="new-password"></label>
      <button class="btn primary full"><?= icon('user-plus') ?>Create account</button>
    </form>
  </section>

  <section class="panel">
    <h3><?= icon('users') ?>Team members</h3>
    <p class="muted">Deactivating a plumber signs them out at once and hands their open jobs to the other plumbers.</p>
    <div class="list-rows">
    <?php foreach ($rows as $r): $uid = (int)$r['user_id']; ?>
      <div class="list-row">
        <div>
          <b><?= e($r['full_name']) ?><?= $uid === $myId ? ' (you)' : '' ?></b>
          <small><?= e($r['email']) ?> · <?= e(role_label($r['role'])) ?><?= $r['role'] === 'plumber' ? ' · ' . (int)$r['open_jobs'] . ' open job(s)' : '' ?></small>
          <?php if ($uid !== $myId): ?>
          <div class="row-actions">
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="user_toggle">
              <input type="hidden" name="user_id" value="<?= $uid ?>">
              <input type="hidden" name="active" value="<?= $r['is_active'] ? '0' : '1' ?>">
              <button class="link-btn" data-confirm="<?= $r['is_active'] ? 'Deactivate ' . e($r['full_name']) . '? They will be logged out immediately.' : 'Reactivate ' . e($r['full_name']) . '?' ?>"><?= icon('power') ?><?= $r['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
            </form>
            <?php if ($r['is_active']): ?>
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="reset_link">
              <input type="hidden" name="user_id" value="<?= $uid ?>">
              <button class="link-btn"><?= icon('key') ?>Create password reset link</button>
            </form>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <?= status_badge($r['is_active'] ? 'Active' : 'Inactive') ?>
      </div>
    <?php endforeach; ?>
    </div>
  </section>
</div>
