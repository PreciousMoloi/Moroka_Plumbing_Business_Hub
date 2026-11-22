<?php
defined('APP_ROOT') || exit;
$backups = list_backups($config);
$statusLine = function (string $name) use ($pdo): array {
    $row = status_get($pdo, $name);
    $info = $row ? json_decode((string)$row['value'], true) : null;
    if (!$info) {
        return ['class' => 'warning', 'text' => 'Not run yet.'];
    }
    return ['class' => $info['ok'] ? 'success' : 'error', 'text' => date('d M Y H:i', (int)$info['at']) . ' · ' . $info['message']];
};
$lastBackup = $statusLine('backup');
$lastRestore = $statusLine('restore_test');
?>
<div class="two-col">
  <section class="panel">
    <h3><?= icon('database') ?>Automatic backups</h3>
    <p class="muted">A full backup (database and proof-of-payment files) is made automatically every
      <?= (int)$config['backup_interval_hours'] ?> hours, and the newest <?= (int)$config['backup_keep'] ?> are kept.
      After each backup it is restored into a separate test database and checked table by table.</p>
    <div class="alert <?= $lastBackup['class'] ?>"><b>Last backup:</b> <?= e($lastBackup['text']) ?></div>
    <div class="alert <?= $lastRestore['class'] ?>"><b>Last restore test:</b> <?= e($lastRestore['text']) ?></div>
    <?php if (!restore_test_configured($config)): ?>
      <div class="alert warning">Restore testing is switched off. Create a second empty database and add it as <code>restore_test</code> in config.php.</div>
    <?php endif; ?>
    <div class="button-row">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="backup_create"><button class="btn primary"><?= icon('download') ?>Back up now</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="restore_test"><button class="btn secondary"><?= icon('refresh') ?>Test restore of newest backup</button></form>
    </div>
  </section>

  <section class="panel">
    <h3><?= icon('archive') ?>Saved backups</h3>
    <?php if (!$backups): ?>
      <div class="empty">No backups yet.</div>
    <?php else: ?>
      <div class="list-rows">
      <?php foreach ($backups as $b): ?>
        <div class="list-row">
          <div><b><?= e($b['name']) ?></b><small><?= e(date('d M Y H:i', $b['time'])) ?> · <?= number_format($b['size'] / 1024, 1) ?> KB</small></div>
          <a class="btn secondary small" href="index.php?page=backup_download&amp;file=<?= e(rawurlencode($b['name'])) ?>"><?= icon('download') ?>Download</a>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div class="alert warning mt">Download a backup regularly and keep it off this server (for example on an encrypted USB drive or private cloud folder). Backups contain customer, invoice and payment records: never share them or commit them to GitHub.</div>
  </section>
</div>
