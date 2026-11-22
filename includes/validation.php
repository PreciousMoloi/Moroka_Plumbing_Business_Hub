<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/** A problem with what the user entered. Its message is safe to show on screen. */
final class ValidationError extends RuntimeException
{
}

function fail(string $message): never
{
    throw new ValidationError($message);
}

/** Reads a POST field as a trimmed string. Arrays or other odd input become ''. */
function post_str(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

/** Text field with length limits. Returns null for an empty optional field. */
function v_text(string $key, string $label, int $max, bool $required = false, int $min = 1): ?string
{
    $v = post_str($key);
    if ($v === '') {
        if ($required) {
            fail("{$label} is required.");
        }
        return null;
    }
    if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
        fail("{$label} contains invalid characters.");
    }
    $len = mb_strlen($v, 'UTF-8');
    if ($len < $min) {
        fail("{$label} must be at least {$min} characters.");
    }
    if ($len > $max) {
        fail("{$label} must be {$max} characters or fewer.");
    }
    return $v;
}

function v_email(string $key, string $label, bool $required = false): ?string
{
    $v = v_text($key, $label, 150, $required);
    if ($v !== null && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
        fail("{$label} is not a valid email address.");
    }
    return $v === null ? null : strtolower($v);
}

function v_phone(string $key, string $label, bool $required = false): ?string
{
    $v = v_text($key, $label, 30, $required);
    if ($v !== null && !preg_match('/^\+?[0-9 ()\-]{7,20}$/', $v)) {
        fail("{$label} may only contain digits, spaces, brackets, dashes and a leading +, 7 to 20 characters.");
    }
    return $v;
}

/** Date in YYYY-MM-DD format that really exists (rejects 2026-02-31). */
function v_date(string $key, string $label, bool $required = false): ?string
{
    $v = post_str($key);
    if ($v === '') {
        if ($required) {
            fail("{$label} is required.");
        }
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v || (int)$d->format('Y') < 2000 || (int)$d->format('Y') > 2100) {
        fail("{$label} is not a valid date.");
    }
    return $v;
}

function v_enum(string $key, string $label, array $allowed, ?string $default = null): string
{
    $v = post_str($key);
    if ($v === '' && $default !== null) {
        return $default;
    }
    if (!in_array($v, $allowed, true)) {
        fail("Choose a valid {$label}.");
    }
    return $v;
}

/** Positive whole-number ID. */
function v_id(string $key, string $label, bool $required = true): ?int
{
    $v = post_str($key);
    if ($v === '') {
        if ($required) {
            fail("Choose a {$label}.");
        }
        return null;
    }
    if (!ctype_digit($v) || (int)$v < 1) {
        fail("Choose a valid {$label}.");
    }
    return (int)$v;
}

/** Validates a decimal string with at most 2 decimal places. Returns it normalised, e.g. "12.50". */
function v_decimal_value(string $v, string $label, float $min, float $max, bool $allowZero = true): string
{
    $v = trim($v);
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v)) {
        fail("{$label} must be a number with at most 2 decimal places.");
    }
    $n = (float)$v;
    if ($n < $min || $n > $max || (!$allowZero && $n <= 0)) {
        fail("{$label} must be between " . number_format($min, 2) . ' and ' . number_format($max, 2) . '.');
    }
    return number_format($n, 2, '.', '');
}

function v_password(string $key, string $label = 'Password'): string
{
    $v = $_POST[$key] ?? '';
    if (!is_string($v) || $v === '') {
        fail("{$label} is required.");
    }
    if (strlen($v) < 10) {
        fail("{$label} must be at least 10 characters.");
    }
    if (strlen($v) > 200) {
        fail("{$label} must be 200 characters or fewer.");
    }
    return $v;
}

/** New password + confirmation field. */
function v_new_password(string $key = 'password', string $confirmKey = 'password_confirm'): string
{
    $p = v_password($key, 'New password');
    $c = $_POST[$confirmKey] ?? '';
    if (!is_string($c) || !hash_equals($p, $c)) {
        fail('The two passwords do not match.');
    }
    return $p;
}

/** Reference prefix such as MP or MP-Q: capitals, digits and single dashes, max 12 characters. */
function v_prefix(string $key, string $label): string
{
    $v = strtoupper(post_str($key));
    if (!preg_match('/^[A-Z0-9]+(-[A-Z0-9]+)*$/', $v) || strlen($v) > 12) {
        fail("{$label} may only use capital letters, digits and single dashes (max 12 characters), e.g. MP-Q.");
    }
    return $v;
}

/** Confirms that a row exists. */
function require_row(PDO $pdo, string $sql, array $params, string $message): array
{
    $s = $pdo->prepare($sql);
    $s->execute($params);
    $row = $s->fetch();
    if (!$row) {
        fail($message);
    }
    return $row;
}
