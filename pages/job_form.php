<?php
defined('APP_ROOT') || exit;

$editing = $page === 'job_edit';
$j = ['job_id' => '', 'job_reference' => '', 'customer_id' => (int)($_GET['customer'] ?? 0), 'description' => '', 'job_address' => '',
    'scheduled_date' => '', 'status' => 'Pending', 'source_channel' => 'Phone call', 'notes' => ''];
if ($editing) {
    $s = $pdo->prepare('SELECT * FROM jobs WHERE job_id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    $found = $s->fetch();
    if (!$found) {
        echo '<section class="panel"><h3>Job not found</h3><a href="index.php?page=jobs">Back to jobs</a></section>';
        return;
    }
    $j = $found;
}
$customers = $pdo->query('SELECT customer_id, customer_name FROM customers ORDER BY customer_name')->fetchAll();
?>
<section class="panel form-panel">
  <h3><?= $editing ? 'Edit job ' . e($j['job_reference']) : 'New plumbing job' ?></h3>
  <?php if (!$customers): ?>
    <div class="alert warning">Add a customer before creating a job. <a href="index.php?page=customer_new">Add customer →</a></div>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="job_save">
    <input type="hidden" name="job_id" value="<?= e($j['job_id']) ?>">
    <div class="form-grid">
      <label class="span-2">Customer
        <select name="customer_id" required>
          <option value="">Select customer</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int)$c['customer_id'] ?>" <?= selected($c['customer_id'], old('customer_id', $j['customer_id'])) ?>><?= e($c['customer_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="span-2">Job description<textarea name="description" required minlength="3" maxlength="2000" rows="3"><?= e(old('description', $j['description'])) ?></textarea></label>
      <label class="span-2">Service address<textarea name="job_address" rows="2" maxlength="500"><?= e(old('job_address', $j['job_address'])) ?></textarea></label>
      <label>Scheduled date<input type="date" name="scheduled_date" value="<?= e(old('scheduled_date', $j['scheduled_date'])) ?>"></label>
      <label>Request received via
        <select name="source_channel">
          <?php foreach (['Phone call', 'WhatsApp', 'Other'] as $o): ?>
            <option <?= selected($o, old('source_channel', $j['source_channel'])) ?>><?= e($o) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Status
        <select name="status">
          <?php foreach (['Pending', 'In Progress', 'Completed', 'Cancelled'] as $o): ?>
            <option <?= selected($o, old('status', $j['status'])) ?>><?= e($o) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="span-2">Internal notes<textarea name="notes" rows="2" maxlength="1000"><?= e(old('notes', $j['notes'])) ?></textarea></label>
    </div>
    <div class="form-actions">
      <a class="btn secondary" href="index.php?page=jobs">Cancel</a>
      <button class="btn primary"><?= $editing ? 'Save changes' : 'Save job' ?></button>
    </div>
  </form>
  <?php endif; ?>
</section>
