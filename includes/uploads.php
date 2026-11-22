<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

const PROOF_MAX_BYTES = 5 * 1024 * 1024; // 5 MB
const PROOF_TYPES = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
];
const PROOF_FILE_PATTERN = '/^[a-f0-9]{32}\.(pdf|jpg|png)$/';

/**
 * Returns a private storage folder (proofs, backups, locks), creating it if needed.
 * Each folder gets a deny-all .htaccess in case storage_path is inside the web root.
 */
function storage_dir(array $config, string $sub): string
{
    $dir = $config['storage_path'] . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException("Could not create storage folder {$sub}.");
    }
    if (!is_file($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    if (!is_file($dir . '/index.html')) {
        file_put_contents($dir . '/index.html', '');
    }
    return $dir;
}

/**
 * Validates and stores an uploaded proof of payment.
 * Returns null when no file was chosen, otherwise ['file' => ..., 'mime' => ..., 'name' => ...].
 *
 * Checks: upload succeeded, size 1 byte to 5 MB, real content type read from the file itself
 * (the browser's claimed type and the file name are ignored), images must decode as images,
 * PDFs must start with the PDF signature. The file is saved under a random name with an
 * extension chosen by us, in a folder that is never served directly.
 */
function store_proof_upload(array $config, mixed $file): ?array
{
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
        return null;
    }
    $error = (int)$file['error'];
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        fail('The proof of payment file must be 5 MB or smaller.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        fail('The proof of payment could not be uploaded. Please try again.');
    }
    $tmp = (string)$file['tmp_name'];
    $size = filesize($tmp);
    if ($size === false || $size === 0) {
        fail('The proof of payment file is empty.');
    }
    if ($size > PROOF_MAX_BYTES) {
        fail('The proof of payment file must be 5 MB or smaller.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!isset(PROOF_TYPES[$mime])) {
        fail('Proof of payment must be a PDF, JPG or PNG file.');
    }
    if ($mime === 'application/pdf') {
        $head = (string)file_get_contents($tmp, false, null, 0, 5);
        if ($head !== '%PDF-') {
            fail('The PDF file appears to be damaged.');
        }
    } else {
        $info = @getimagesize($tmp);
        if ($info === false || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1
            || $info[0] > 12000 || $info[1] > 12000) {
            fail('The image file appears to be damaged.');
        }
    }

    $name = bin2hex(random_bytes(16)) . '.' . PROOF_TYPES[$mime];
    $dest = storage_dir($config, 'proofs') . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        fail('The proof of payment could not be saved. Please try again.');
    }
    @chmod($dest, 0640);

    return ['file' => $name, 'mime' => $mime, 'name' => safe_download_name((string)($file['name'] ?? ''), PROOF_TYPES[$mime])];
}

/** A tidy file name for downloads: letters, digits, dot, dash, underscore and space only. */
function safe_download_name(string $original, string $ext): string
{
    $base = pathinfo(basename(str_replace('\\', '/', $original)), PATHINFO_FILENAME);
    $base = trim((string)preg_replace('/[^A-Za-z0-9._ -]/', '', $base), ' .');
    if ($base === '') {
        $base = 'proof-of-payment';
    }
    return mb_substr($base, 0, 100) . '.' . $ext;
}

function delete_proof_file(array $config, ?string $file): void
{
    if ($file && preg_match(PROOF_FILE_PATTERN, $file)) {
        $path = $config['storage_path'] . '/proofs/' . $file;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/** Sends a stored proof to a signed-in user. Images open in the browser; PDFs download. */
function send_proof(array $config, array $payment): never
{
    $file = (string)($payment['proof_file'] ?? '');
    $path = $config['storage_path'] . '/proofs/' . $file;
    if (!preg_match(PROOF_FILE_PATTERN, $file) || !is_file($path)) {
        http_response_code(404);
        exit('Proof of payment not found.');
    }
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    $mime = array_search($ext, PROOF_TYPES, true) ?: 'application/octet-stream';
    $name = safe_download_name((string)($payment['proof_name'] ?? ''), $ext);
    $disposition = $ext === 'pdf' ? 'attachment' : 'inline';

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
