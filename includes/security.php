<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

const SESSION_IDLE_SECONDS = 7200;        // log out after 2 hours without activity
const THROTTLE_WINDOW = 900;              // 15 minutes
const THROTTLE_MAX_PER_ACCOUNT = 5;       // failed attempts per email + IP address in the window
const THROTTLE_MAX_PER_IP = 50;           // failed attempts per IP address in the window
const RESET_LINK_SECONDS = 3600;          // reset links work for 1 hour

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)'); // location is shared from the job chat
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; "
        . "font-src https://fonts.gstatic.com; img-src 'self' data:; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'");
    header('Cache-Control: no-store, private');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function start_secure_session(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('moroka_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    $now = time();
    if (isset($_SESSION['last_seen']) && $now - (int)$_SESSION['last_seen'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['flash'] = ['message' => 'You were logged out after 2 hours of inactivity.', 'type' => 'warning'];
    }
    $_SESSION['last_seen'] = $now;
}

// ---------------------------------------------------------------------------
// CSRF protection: every POST must carry the session's token.
// ---------------------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    // When an upload is bigger than PHP's post_max_size, PHP throws the whole form away.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        if (wants_json()) {
            json_out(['ok' => false, 'error' => 'The request was too large.'], 413);
        }
        http_response_code(413);
        exit('The upload was too large. Proof of payment files must be 5 MB or smaller. Please go back and try again.');
    }
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token) || $token === '') {
        if (wants_json()) {
            json_out(['ok' => false, 'reload' => true, 'error' => 'This page is out of date. This usually happens when someone '
                . 'logs in or out in another tab of the same browser. Refresh the page to continue.'], 419);
        }
        http_response_code(419);
        exit('Your session expired. Please go back, refresh the page and try again.');
    }
}

// ---------------------------------------------------------------------------
// Login state. The user is re-checked against the database on every request, so a
// deactivated account or a changed password signs that person out everywhere at once.
// ---------------------------------------------------------------------------

function sign_in(array $u): void
{
    session_regenerate_id(true);
    unset($_SESSION['just_registered']);
    $_SESSION['user'] = [
        'user_id' => (int)$u['user_id'],
        'full_name' => $u['full_name'],
        'email' => $u['email'],
        'role' => $u['role'],
        'customer_id' => isset($u['customer_id']) ? (int)$u['customer_id'] : 0,
        'session_version' => (int)$u['session_version'],
    ];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function sign_out(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

function require_login(PDO $pdo): void
{
    $user = current_user();
    if (!$user) {
        if (wants_json()) {
            json_out(['ok' => false, 'reload' => true, 'error' => 'You have been logged out. Refresh the page to log in again.'], 401);
        }
        redirect('index.php?page=login');
    }
    $s = $pdo->prepare('SELECT user_id, full_name, email, role, customer_id, is_active, session_version FROM users WHERE user_id = ?');
    $s->execute([$user['user_id']]);
    $row = $s->fetch();
    if (!$row || (int)$row['is_active'] !== 1 || (int)$row['session_version'] !== (int)$user['session_version']) {
        sign_out();
        if (wants_json()) {
            json_out(['ok' => false, 'reload' => true, 'error' => 'You have been logged out. Refresh the page to log in again.'], 401);
        }
        flash('You have been logged out. Please log in again.', 'warning');
        redirect('index.php?page=login');
    }
    // Pick up name or role changes immediately.
    $_SESSION['user']['full_name'] = $row['full_name'];
    $_SESSION['user']['email'] = $row['email'];
    $_SESSION['user']['role'] = $row['role'];
    $_SESSION['user']['customer_id'] = (int)($row['customer_id'] ?? 0);
}

function require_owner(): void
{
    if (!is_owner()) {
        http_response_code(403);
        exit('Owner access required.');
    }
}

// ---------------------------------------------------------------------------
// Rate limiting for login and account recovery
// ---------------------------------------------------------------------------

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** Keys for "this email from this IP" and "this IP". Stored hashed, never as plain text. */
function throttle_keys(string $kind, string $email): array
{
    return [
        'account' => hash('sha256', $kind . '|' . strtolower(trim($email)) . '|' . client_ip()),
        'ip' => hash('sha256', $kind . '|ip|' . client_ip()),
    ];
}

function is_throttled(PDO $pdo, array $keys): bool
{
    $since = time() - THROTTLE_WINDOW;
    $s = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE throttle_key = ? AND attempted_at > ?');
    $s->execute([$keys['account'], $since]);
    if ((int)$s->fetchColumn() >= THROTTLE_MAX_PER_ACCOUNT) {
        return true;
    }
    $s->execute([$keys['ip'], $since]);
    return (int)$s->fetchColumn() >= THROTTLE_MAX_PER_IP;
}

function record_failure(PDO $pdo, array $keys): void
{
    $now = time();
    $ins = $pdo->prepare('INSERT INTO login_attempts(throttle_key, attempted_at) VALUES (?, ?)');
    $ins->execute([$keys['account'], $now]);
    $ins->execute([$keys['ip'], $now]);
    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$now - 86400]);
}

function clear_failures(PDO $pdo, array $keys): void
{
    $pdo->prepare('DELETE FROM login_attempts WHERE throttle_key = ?')->execute([$keys['account']]);
}

/** Checks email + password. Takes the same time whether or not the email exists. */
function check_credentials(PDO $pdo, string $email, string $password): ?array
{
    $s = $pdo->prepare('SELECT * FROM users WHERE email = ?');
    $s->execute([strtolower(trim($email))]);
    $u = $s->fetch();
    // A real bcrypt hash of a random throw-away password, so unknown emails cost the same time.
    $hash = $u['password_hash'] ?? '$2y$10$C8IaJJPd2ACnuayYCr6OM.L7DN0y56qAjYngr86EJFo69t6RIznMW';
    $ok = password_verify($password, $hash);
    if (!$u || !$ok || (int)$u['is_active'] !== 1) {
        return null;
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $u['user_id']]);
    }
    return $u;
}

/** Sets a new password and signs the user out of every other session. */
function set_password(PDO $pdo, int $userId, string $password): void
{
    $pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE user_id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
}

// ---------------------------------------------------------------------------
// Recovery codes (owners) and one-time reset links (created by an owner for any account)
// ---------------------------------------------------------------------------

/** 20 random characters from an alphabet without look-alikes, shown as XXXXX-XXXXX-XXXXX-XXXXX. */
function new_recovery_code(): string
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $chars = '';
    for ($i = 0; $i < 20; $i++) {
        $chars .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return implode('-', str_split($chars, 5));
}

function normalise_recovery_code(string $code): string
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';
}

/** Creates and stores a new recovery code for a user and returns it (shown once). */
function issue_recovery_code(PDO $pdo, int $userId): string
{
    $code = new_recovery_code();
    $pdo->prepare('UPDATE users SET recovery_hash = ? WHERE user_id = ?')
        ->execute([password_hash(normalise_recovery_code($code), PASSWORD_DEFAULT), $userId]);
    return $code;
}

/** Creates a one-time reset link token. Only its SHA-256 hash is stored. */
function create_reset_token(PDO $pdo, int $userId, int $createdBy, int $seconds = RESET_LINK_SECONDS): string
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('INSERT INTO password_resets(user_id, token_hash, expires_at, created_by) VALUES (?,?,?,?)')
        ->execute([$userId, hash('sha256', $token), time() + $seconds, $createdBy]);
    return $token;
}

/** Returns the active user that a valid, unused, unexpired token belongs to, or null. */
function find_reset_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $s = $pdo->prepare('SELECT r.reset_id, u.user_id, u.full_name, u.email
        FROM password_resets r JOIN users u ON u.user_id = r.user_id
        WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ? AND u.is_active = 1');
    $s->execute([hash('sha256', $token), time()]);
    $row = $s->fetch();
    return $row ?: null;
}
