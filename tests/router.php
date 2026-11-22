<?php
// Test-server router: answer unknown paths with 404, as Apache does, instead of PHP's built-in
// server quietly running index.php. This keeps the tests honest about URLs.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && !file_exists($_SERVER['DOCUMENT_ROOT'] . $path)) {
    http_response_code(404);
    echo 'Not Found';
    return true;
}
return false;
