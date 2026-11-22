<?php
defined('APP_ROOT') || exit;
// $html and $type come from index.php
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Moroka Plumbing <?= $type === 'quotation' ? 'quotation' : 'invoice' ?></title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="print-body">
<div class="print-actions">
  <a class="btn secondary" href="index.php?page=<?= $type === 'quotation' ? 'quotations' : 'invoices' ?>"><?= icon('arrow-left') ?>Back</a>
  <button class="btn primary" type="button" data-print><?= icon('printer') ?>Print / Save as PDF</button>
</div>
<?= $html ?>
<script src="assets/app.js"></script>
</body>
</html>
