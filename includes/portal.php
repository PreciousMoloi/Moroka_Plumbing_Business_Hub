<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * Roles, job assignment, job chat and customer proof-of-payment submissions.
 *
 * Roles
 *   owner    - everything, including team accounts, settings and backups
 *   admin    - office work: customers, jobs, quotes, invoices, payments, verifying proofs
 *   plumber  - only the jobs assigned to them: status updates and chat with the customer
 *   customer - only their own requests, invoices, quotations and proof submissions
 */

const OFFICE_ROLES = ['owner', 'admin'];
const STAFF_ROLES = ['owner', 'admin', 'plumber'];
const ALL_ROLES = ['owner', 'admin', 'plumber', 'customer'];

const SERVICE_TYPES = [
    'Burst pipe' => 'droplet',
    'Burst geyser' => 'flame',
    'Blocked drain' => 'filter',
    'Leaking pipe' => 'droplets',
    'Tiling' => 'grid',
    'Bathroom renovation' => 'bath',
    'Other' => 'wrench',
];
const URGENCY_LEVELS = ['Normal', 'Urgent', 'Emergency'];
const OPEN_JOB_STATUSES = ['Pending', 'In Progress'];
const MESSAGE_MAX_LENGTH = 1000;

function role(): string
{
    return (string)(current_user()['role'] ?? '');
}

function has_role(array $roles): bool
{
    return in_array(role(), $roles, true);
}

function is_office(): bool
{
    return has_role(OFFICE_ROLES);
}

function role_label(string $role): string
{
    return match ($role) {
        'owner' => 'Owner',
        'admin' => 'Office administrator',
        'plumber' => 'Plumber',
        'customer' => 'Customer',
        default => ucfirst($role),
    };
}

/** Stops the request with 403 unless the signed-in user has one of the roles. */
function require_role(array $roles): void
{
    if (!has_role($roles)) {
        http_response_code(403);
        exit('You do not have access to this page.');
    }
}

/** Staff email addresses must use the business domain, e.g. thabo@moroka.co.za. */
function staff_domain(array $config): string
{
    return strtolower(trim((string)$config['staff_email_domain'], " @"));
}

function is_staff_email(array $config, string $email): bool
{
    return str_ends_with(strtolower($email), '@' . staff_domain($config));
}

/** Validates the part before @ and returns the full staff email. */
function v_staff_email(array $config, string $key): string
{
    $local = strtolower(post_str($key));
    if ($local === '') {
        fail('Enter the first part of the email address (before @' . staff_domain($config) . ').');
    }
    if (str_contains($local, '@')) {
        [$local, $domain] = explode('@', $local, 2);
        if ($domain !== staff_domain($config)) {
            fail('Staff email addresses must end with @' . staff_domain($config) . '.');
        }
    }
    if (!preg_match('/^[a-z0-9]+([._-][a-z0-9]+)*$/', $local) || strlen($local) > 64) {
        fail('The email name may only use letters, numbers and single dots, dashes or underscores, e.g. thabo.moroka');
    }
    return $local . '@' . staff_domain($config);
}

// ---------------------------------------------------------------------------
// Simple rate limits (re-uses the login_attempts table with hashed keys)
// ---------------------------------------------------------------------------

/** Records one use of $key and returns true if it has now been used more than $max times in $window seconds. */
function rate_limited(PDO $pdo, string $key, int $max, int $window): bool
{
    $hash = hash('sha256', 'rate|' . $key);
    $s = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE throttle_key = ? AND attempted_at > ?');
    $s->execute([$hash, time() - $window]);
    if ((int)$s->fetchColumn() >= $max) {
        return true;
    }
    $pdo->prepare('INSERT INTO login_attempts(throttle_key, attempted_at) VALUES (?, ?)')->execute([$hash, time()]);
    return false;
}

// ---------------------------------------------------------------------------
// Job access and assignment
// ---------------------------------------------------------------------------

/** Loads a job with customer and plumber details if the signed-in user may see it, otherwise null. */
function accessible_job(PDO $pdo, int $jobId): ?array
{
    $s = $pdo->prepare('SELECT j.*, c.customer_name, c.phone AS customer_phone, c.email AS customer_email, c.address AS customer_address,
            p.full_name AS plumber_name, p.phone AS plumber_phone
        FROM jobs j
        JOIN customers c ON c.customer_id = j.customer_id
        LEFT JOIN users p ON p.user_id = j.assigned_to
        WHERE j.job_id = ?');
    $s->execute([$jobId]);
    $job = $s->fetch();
    if (!$job) {
        return null;
    }
    $user = current_user();
    $allowed = match ($user['role'] ?? '') {
        'owner', 'admin' => true,
        'plumber' => (int)$job['assigned_to'] === (int)$user['user_id'],
        'customer' => !empty($user['customer_id']) && (int)$job['customer_id'] === (int)$user['customer_id'],
        default => false,
    };
    return $allowed ? $job : null;
}

/**
 * Picks the active plumber with the fewest open jobs. Ties go to whoever was assigned work
 * longest ago (or never), so work is shared out fairly. Returns null if there are no plumbers.
 */
function pick_plumber(PDO $pdo, ?int $exclude = null): ?int
{
    // Wrapped in a derived table so the ORDER BY uses plain columns (works the same on MySQL, MariaDB and SQLite).
    $s = $pdo->prepare("SELECT t.user_id FROM (
            SELECT u.user_id,
                (SELECT COUNT(*) FROM jobs j WHERE j.assigned_to = u.user_id AND j.status IN ('Pending', 'In Progress')) AS open_jobs,
                COALESCE((SELECT MAX(j2.assigned_at) FROM jobs j2 WHERE j2.assigned_to = u.user_id), 0) AS last_assigned
            FROM users u
            WHERE u.role = 'plumber' AND u.is_active = 1 AND u.user_id <> ?
        ) t
        ORDER BY t.open_jobs ASC, t.last_assigned ASC, t.user_id ASC
        LIMIT 1");
    $s->execute([$exclude ?? 0]);
    $id = $s->fetchColumn();
    return $id === false ? null : (int)$id;
}

/** Assigns (or unassigns, with null) a job and posts a note in the job chat. */
function assign_job(PDO $pdo, int $jobId, ?int $plumberId): void
{
    $name = null;
    if ($plumberId !== null) {
        $p = $pdo->prepare("SELECT full_name FROM users WHERE user_id = ? AND role = 'plumber' AND is_active = 1");
        $p->execute([$plumberId]);
        $name = $p->fetchColumn();
        if ($name === false) {
            fail('Choose an active plumber.');
        }
    }
    $pdo->prepare('UPDATE jobs SET assigned_to = ?, assigned_at = ? WHERE job_id = ?')
        ->execute([$plumberId, $plumberId ? time() : null, $jobId]);
    post_system_message($pdo, $jobId, $plumberId ? "Assigned to {$name}." : 'Waiting for a plumber to be assigned.');
}

/** Gives every open job of a plumber who is leaving to someone else (used when an account is deactivated). */
function reassign_open_jobs(PDO $pdo, int $plumberId): int
{
    $s = $pdo->prepare("SELECT job_id FROM jobs WHERE assigned_to = ? AND status IN ('Pending', 'In Progress') ORDER BY job_id");
    $s->execute([$plumberId]);
    $count = 0;
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $jobId) {
        assign_job($pdo, (int)$jobId, pick_plumber($pdo, $plumberId));
        $count++;
    }
    return $count;
}

// ---------------------------------------------------------------------------
// Job chat
// ---------------------------------------------------------------------------

/** Saves a chat message from the signed-in user. Returns the new message ID. */
function post_message(PDO $pdo, int $jobId, ?string $text, ?array $location): int
{
    $pdo->prepare('INSERT INTO job_messages(job_id, sender_id, kind, body, latitude, longitude, accuracy_m, created_at)
            VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$jobId, current_user()['user_id'], $location ? 'location' : 'text', $text,
            $location['lat'] ?? null, $location['lng'] ?? null, $location['accuracy'] ?? null, date('Y-m-d H:i:s')]);
    $id = (int)$pdo->lastInsertId();
    if ($location) {
        $pdo->prepare('UPDATE jobs SET location_lat = ?, location_lng = ?, location_at = ? WHERE job_id = ?')
            ->execute([$location['lat'], $location['lng'], time(), $jobId]);
    }
    return $id;
}

function post_system_message(PDO $pdo, int $jobId, string $text): void
{
    $pdo->prepare("INSERT INTO job_messages(job_id, sender_id, kind, body, created_at) VALUES (?, NULL, 'system', ?, ?)")
        ->execute([$jobId, $text, date('Y-m-d H:i:s')]);
}

/** Messages after $afterId, oldest first, shaped for the page and the JSON feed. */
function job_messages(PDO $pdo, int $jobId, int $afterId = 0): array
{
    $s = $pdo->prepare('SELECT m.*, u.full_name, u.role FROM job_messages m LEFT JOIN users u ON u.user_id = m.sender_id
        WHERE m.job_id = ? AND m.message_id > ? ORDER BY m.message_id LIMIT 300');
    $s->execute([$jobId, $afterId]);
    $me = (int)current_user()['user_id'];
    $out = [];
    foreach ($s->fetchAll() as $m) {
        $out[] = [
            'id' => (int)$m['message_id'],
            'kind' => $m['kind'],
            'body' => (string)($m['body'] ?? ''),
            'lat' => $m['latitude'] !== null ? (float)$m['latitude'] : null,
            'lng' => $m['longitude'] !== null ? (float)$m['longitude'] : null,
            'accuracy' => $m['accuracy_m'] !== null ? (int)$m['accuracy_m'] : null,
            'sender' => $m['kind'] === 'system' ? 'Moroka Plumbing' : (string)($m['full_name'] ?? 'Former user'),
            'role' => $m['kind'] === 'system' ? 'system' : role_label((string)($m['role'] ?? '')),
            'mine' => $m['sender_id'] !== null && (int)$m['sender_id'] === $me,
            // created_at is always written by PHP in the business time zone (see post_message).
            'time' => date('d M H:i', strtotime((string)$m['created_at']) ?: time()),
        ];
    }
    return $out;
}

function mark_messages_read(PDO $pdo, int $jobId): void
{
    $s = $pdo->prepare('SELECT COALESCE(MAX(message_id), 0) FROM job_messages WHERE job_id = ?');
    $s->execute([$jobId]);
    $last = (int)$s->fetchColumn();
    $uid = (int)current_user()['user_id'];
    $pdo->prepare('DELETE FROM job_message_reads WHERE job_id = ? AND user_id = ?')->execute([$jobId, $uid]);
    $pdo->prepare('INSERT INTO job_message_reads(job_id, user_id, last_read_id) VALUES (?,?,?)')->execute([$jobId, $uid, $last]);
}

/** Unread message counts per job for the signed-in user: [job_id => count]. */
function unread_counts(PDO $pdo, array $jobIds): array
{
    $jobIds = array_values(array_unique(array_map('intval', $jobIds)));
    if (!$jobIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($jobIds), '?'));
    $uid = (int)current_user()['user_id'];
    $s = $pdo->prepare("SELECT m.job_id, COUNT(*) AS unread FROM job_messages m
        LEFT JOIN job_message_reads r ON r.job_id = m.job_id AND r.user_id = ?
        WHERE m.job_id IN ({$in}) AND (m.sender_id IS NULL OR m.sender_id <> ?) AND m.message_id > COALESCE(r.last_read_id, 0)
        GROUP BY m.job_id");
    // Values in the same order as the ? marks: reads.user_id, the job IDs, then sender_id.
    $s->execute([$uid, ...$jobIds, $uid]);
    $out = [];
    foreach ($s->fetchAll() as $r) {
        $out[(int)$r['job_id']] = (int)$r['unread'];
    }
    return $out;
}

/** Total unread messages across the jobs this user can see (customers: their jobs; plumbers: assigned; office: open jobs). */
function total_unread(PDO $pdo): int
{
    $s = match (role()) {
        'customer' => $pdo->prepare('SELECT job_id FROM jobs WHERE customer_id = ?'),
        'plumber' => $pdo->prepare('SELECT job_id FROM jobs WHERE assigned_to = ?'),
        default => $pdo->prepare("SELECT job_id FROM jobs WHERE status IN ('Pending', 'In Progress') AND ? > 0"),
    };
    $s->execute([role() === 'customer' ? my_customer_id() : (int)current_user()['user_id']]);
    return array_sum(unread_counts($pdo, $s->fetchAll(PDO::FETCH_COLUMN)));
}

function maps_url(float $lat, float $lng): string
{
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(sprintf('%.6f,%.6f', $lat, $lng));
}

/** Validates optional latitude/longitude/accuracy fields. Returns null when no location was sent. */
function v_location(): ?array
{
    $lat = post_str('latitude');
    $lng = post_str('longitude');
    if ($lat === '' && $lng === '') {
        return null;
    }
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
        fail('The location could not be read. Please try sharing it again.');
    }
    $acc = post_str('accuracy');
    return [
        'lat' => round((float)$lat, 6),
        'lng' => round((float)$lng, 6),
        'accuracy' => is_numeric($acc) ? max(0, min(100000, (int)round((float)$acc))) : null,
    ];
}

// ---------------------------------------------------------------------------
// Customer helpers
// ---------------------------------------------------------------------------

function my_customer_id(): int
{
    return (int)(current_user()['customer_id'] ?? 0);
}

/** Pending proof submissions per invoice: [invoice_id => count]. */
function pending_submissions(PDO $pdo, ?int $customerId = null): array
{
    $sql = "SELECT invoice_id, COUNT(*) AS n FROM payment_submissions WHERE status = 'Pending'";
    $params = [];
    if ($customerId !== null) {
        $sql .= ' AND customer_id = ?';
        $params[] = $customerId;
    }
    $s = $pdo->prepare($sql . ' GROUP BY invoice_id');
    $s->execute($params);
    $out = [];
    foreach ($s->fetchAll() as $r) {
        $out[(int)$r['invoice_id']] = (int)$r['n'];
    }
    return $out;
}

/** The status a customer sees: an uploaded proof shows as "Awaiting verification" until the office reviews it. */
function customer_invoice_status(array $invoice, array $pending): string
{
    if (!empty($pending[(int)$invoice['invoice_id']]) && $invoice['status'] !== 'Paid') {
        return 'Awaiting verification';
    }
    return (string)$invoice['status'];
}

/** Copies a stored proof file to a new random name (so a payment and a submission never share one file). */
function copy_proof_file(array $config, string $file): string
{
    if (!preg_match(PROOF_FILE_PATTERN, $file)) {
        throw new RuntimeException('Unexpected proof file name.');
    }
    $dir = storage_dir($config, 'proofs');
    $new = bin2hex(random_bytes(16)) . '.' . pathinfo($file, PATHINFO_EXTENSION);
    if (!is_file($dir . '/' . $file) || !copy($dir . '/' . $file, $dir . '/' . $new)) {
        throw new RuntimeException('The proof file could not be copied.');
    }
    @chmod($dir . '/' . $new, 0640);
    return $new;
}
