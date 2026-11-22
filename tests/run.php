<?php
declare(strict_types=1);

/*
 * Automated end-to-end, security and validation tests.
 *
 *   php tests/run.php                       uses a throw-away SQLite database (no setup needed)
 *   php tests/run.php --mysql=/path/to/test-config.php
 *                                           runs the same tests against MySQL/MariaDB. The config must point
 *                                           to EMPTY databases whose names contain "test" (both db_name and
 *                                           restore_test.db_name): ALL TABLES IN THEM ARE DELETED.
 *
 * The suite starts PHP's built-in web server, then uses the app through HTTP exactly like a browser:
 * real forms, real CSRF tokens, real cookies and real file uploads.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/includes/functions.php';
require APP_ROOT . '/includes/validation.php';
require APP_ROOT . '/includes/security.php';
require APP_ROOT . '/includes/uploads.php';
require APP_ROOT . '/includes/backup.php';
date_default_timezone_set('Africa/Johannesburg');

// ============================================================================ tiny test framework
$PASS = 0;
$FAIL = [];
$SECTION = '';
function section(string $name): void
{
    global $SECTION;
    $SECTION = $name;
    echo "\n== {$name}\n";
}
function check(bool $ok, string $name, string $detail = ''): void
{
    clearstatcache();
    global $PASS, $FAIL, $SECTION;
    if ($ok) {
        $PASS++;
        echo "  ✓ {$name}\n";
    } else {
        $FAIL[] = "[{$SECTION}] {$name}" . ($detail !== '' ? " — {$detail}" : '');
        echo "  ✗ {$name}" . ($detail !== '' ? "\n      {$detail}" : '') . "\n";
    }
}
function snippet(string $body): string
{
    if (preg_match('/<div class="alert (?:error|warning)">(.*?)<\/div>/s', $body, $m)) {
        return 'alert: ' . trim(strip_tags($m[1]));
    }
    return substr(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '', 0, 300);
}

// ============================================================================ HTTP client
final class Client
{
    public string $csrf = '';
    private string $jar;

    public function __construct(private string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'jar');
    }

    public function cookie(string $name): ?string
    {
        foreach (file($this->jar) ?: [] as $line) {
            $parts = explode("\t", trim($line));
            if (count($parts) === 7 && $parts[5] === $name) {
                return $parts[6];
            }
        }
        return null;
    }

    /** @return array{status:int, headers:array, body:string, location:?string} */
    public function request(string $method, string $path, array $data = [], bool $multipart = false, array $extraHeaders = []): array
    {
        $ch = curl_init($this->base . '/' . ltrim($path, '/'));
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $extraHeaders,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $headers[strtolower(trim($p[0]))][] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $data : http_build_query($data));
        }
        $body = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/', $body, $m)) {
            $this->csrf = $m[1];
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'location' => $headers['location'][0] ?? null];
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /** POSTs a form with this session's CSRF token (unless 'csrf' is given), following one redirect. */
    public function post(string $path, array $data, bool $follow = true, array $files = []): array
    {
        if (!array_key_exists('csrf', $data)) {
            $data['csrf'] = $this->csrf;
        } elseif ($data['csrf'] === null) {
            unset($data['csrf']);
        }
        $multipart = $files !== [];
        if ($multipart) {
            $flat = [];
            foreach ($data as $k => $v) {
                if (is_array($v)) {
                    foreach (array_values($v) as $i => $vv) {
                        $flat["{$k}[{$i}]"] = $vv;
                    }
                } else {
                    $flat[$k] = $v;
                }
            }
            $data = $flat + $files;
        }
        $r = $this->request('POST', $path, $data, $multipart);
        if ($follow && in_array($r['status'], [301, 302, 303], true) && $r['location']) {
            $next = $this->get($r['location']);
            $next['redirected_from'] = $r;
            return $next;
        }
        return $r;
    }
}

// ============================================================================ environment
$opts = getopt('', ['mysql:']);
$tmp = sys_get_temp_dir() . '/moroka-tests-' . bin2hex(random_bytes(4));
mkdir($tmp . '/storage', 0777, true);
$cronKey = bin2hex(random_bytes(20));

if (isset($opts['mysql'])) {
    $cfg = app_config(require $opts['mysql']);
    if (!str_contains($cfg['db_name'], 'test') || !str_contains((string)($cfg['restore_test']['db_name'] ?? ''), 'test')) {
        fwrite(STDERR, "Refusing to run: db_name and restore_test.db_name must both contain 'test'.\n");
        exit(2);
    }
    $cfg['storage_path'] = $tmp . '/storage';
    $cfg['backup_keep'] = 3;
    $cfg['cron_key'] = $cronKey;
    $cfg['app_url'] = '';
    $db = db_connect($cfg);
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (backup_tables($db) as $t) {
        $db->exec('DROP TABLE ' . quote_ident($t));
    }
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    foreach (split_sql((string)file_get_contents(APP_ROOT . '/schema.sql'), true) as $stmt) {
        $db->exec($stmt);
    }
} else {
    $cfg = app_config([
        'db_driver' => 'sqlite',
        'db_path' => $tmp . '/app.sqlite',
        'storage_path' => $tmp . '/storage',
        'backup_keep' => 3,
        'cron_key' => $cronKey,
        'restore_test' => ['db_driver' => 'sqlite', 'db_path' => $tmp . '/restore-test.sqlite'],
    ]);
    $db = db_connect($cfg);
    foreach (split_sql((string)file_get_contents(__DIR__ . '/schema.sqlite.sql'), false) as $stmt) {
        $db->exec($stmt);
    }
}
$configFile = $tmp . '/config.php';
file_put_contents($configFile, '<?php return ' . var_export($cfg, true) . ';');
putenv('MOROKA_CONFIG=' . $configFile); // for the command-line scripts started by the tests

function one(string $sql, array $p = []): mixed
{
    global $db;
    $s = $db->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
}

$port = 18000 + random_int(0, 1999);
$server = proc_open(
    [PHP_BINARY, '-d', 'upload_max_filesize=6M', '-d', 'post_max_size=8M', '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-d', 'error_log=' . $tmp . '/php-errors.log', '-S', "127.0.0.1:{$port}", '-t', APP_ROOT],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']],
    $pipes,
    APP_ROOT,
    array_merge(getenv(), ['MOROKA_CONFIG' => $configFile])
);
register_shutdown_function(function () use ($server) {
    proc_terminate($server);
});
$base = "http://127.0.0.1:{$port}";
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port)) {
        break;
    }
    usleep(100000);
}
echo "Testing against {$base} using " . db_driver($db) . " (temp files in {$tmp})\n";

$owner = new Client($base);
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$year = date('Y');
$PNG = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$PDF = "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<< /Root 1 0 R >>\n%%EOF\n";
function upload(string $tmpDir, string $name, string $content, string $claimedType): CURLFile
{
    $path = $tmpDir . '/' . bin2hex(random_bytes(4)) . '-' . $name;
    file_put_contents($path, $content);
    return new CURLFile($path, $claimedType, $name);
}

// ============================================================================ tests
section('Schema: SQLite test schema matches the real MySQL schema');
$parseCols = function (string $sql): array {
    $out = [];
    preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`?\s*\((.*?)\n\)/s', $sql, $m, PREG_SET_ORDER);
    foreach ($m as $t) {
        foreach (explode("\n", $t[2]) as $line) {
            if (preg_match('/^\s+(\w+)\s+(INT|INTEGER|BIGINT|VARCHAR|CHAR|TEXT|DATE|TIMESTAMP|DECIMAL|ENUM|TINYINT)/i', $line, $c)) {
                $out[$t[1]][] = $c[1];
            }
        }
    }
    ksort($out);
    return $out;
};
$mysqlCols = $parseCols((string)file_get_contents(APP_ROOT . '/schema.sql'));
$sqliteCols = $parseCols((string)file_get_contents(__DIR__ . '/schema.sqlite.sql'));
check(count($mysqlCols) === 15, 'schema.sql defines 15 tables', (string)count($mysqlCols));
check($mysqlCols === $sqliteCols, 'every table and column is identical in both schemas',
    json_encode(array_diff_key($mysqlCols, $sqliteCols)) . json_encode(array_diff_key($sqliteCols, $mysqlCols)));
check(!str_contains((string)file_get_contents(APP_ROOT . '/schema.sql'), '9340709333')
    && !str_contains((string)file_get_contents(APP_ROOT . '/schema.sql'), '078 944 5009'), 'no real bank account or phone number in schema.sql');

section('Unit: validation helpers');
$tryV = function (callable $fn): ?string {
    try {
        $fn();
        return null;
    } catch (ValidationError $e) {
        return $e->getMessage();
    }
};
$_POST = ['d' => '2026-02-31'];
check($tryV(fn() => v_date('d', 'Date')) !== null, 'rejects impossible date 2026-02-31');
$_POST = ['d' => '2026-02-28'];
check($tryV(fn() => v_date('d', 'Date')) === null, 'accepts valid date');
$_POST = ['x' => ['array']];
check(post_str('x') === '', 'array input where text expected becomes empty, not an error');
check($tryV(fn() => v_decimal_value('12.345', 'Amount', 0, 100)) !== null, 'rejects 3 decimal places');
check($tryV(fn() => v_decimal_value('-5', 'Amount', 0, 100)) !== null, 'rejects negative amounts');
check($tryV(fn() => v_decimal_value('1e3', 'Amount', 0, 10000)) !== null, 'rejects scientific notation');
check(v_decimal_value('7.5', 'Amount', 0, 100) === '7.50', 'normalises 7.5 to 7.50');
$_POST = ['p' => 'MP-Q'];
check(v_prefix('p', 'Prefix') === 'MP-Q', 'accepts prefix MP-Q');
foreach (['MP_Q', 'MP%', '-MP', 'MP--Q', 'TOOLONGPREFIX1', "MP'"] as $bad) {
    $_POST = ['p' => $bad];
    check($tryV(fn() => v_prefix('p', 'Prefix')) !== null, "rejects prefix {$bad}");
}
$_POST = ['ph' => '<script>'];
check($tryV(fn() => v_phone('ph', 'Phone')) !== null, 'rejects phone with markup');
$_POST = ['t' => "bad\x00null"];
check($tryV(fn() => v_text('t', 'Text', 100)) !== null, 'rejects control characters');
$_POST = [];
check(count(split_sql("INSERT INTO t VALUES ('a;b'), ('it''s'); -- comment;\nSELECT 'x\\';y';", true)) === 2,
    'SQL splitter ignores semicolons inside strings and comments');
check(normalise_recovery_code(' abcde-fghjk ') === 'ABCDEFGHJK', 'recovery code input is normalised');

section('Setup and first sign-in');
$r = $owner->get('index.php');
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=login'), 'signed-out visitors are sent to sign in');
$r = $owner->get('index.php?page=login');
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=setup'), 'with no accounts, sign-in goes to setup');
$r = $owner->get('index.php?page=setup');
check($r['status'] === 200 && str_contains($r['body'], 'Create owner account'), 'setup page shows');
$h = (new Client($base))->get('index.php?page=setup')['headers']; // fresh visitor, so a new session cookie is set
check(str_contains($h['content-security-policy'][0] ?? '', "script-src 'self'"), 'Content-Security-Policy header sent');
check(($h['x-frame-options'][0] ?? '') === 'DENY', 'X-Frame-Options: DENY (no clickjacking)');
check(($h['x-content-type-options'][0] ?? '') === 'nosniff', 'X-Content-Type-Options: nosniff');
$setCookie = implode(' | ', $h['set-cookie'] ?? []);
check(stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Lax') !== false, 'session cookie is HttpOnly and SameSite', $setCookie);
check(!preg_match('/<script(?![^>]*src=)/i', $r['body']), 'no inline scripts on pages');

$r = $owner->post('index.php?page=setup', ['csrf' => null, 'full_name' => 'Thabo Test', 'email' => 'owner@example.test',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 419, 'setup without CSRF token is rejected (419)');
$r = $owner->post('index.php?page=setup', ['csrf' => str_repeat('a', 64), 'full_name' => 'Thabo Test', 'email' => 'owner@example.test',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 419, 'setup with a wrong CSRF token is rejected (419)');
$owner->get('index.php?page=setup');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email' => 'owner@example.test', 'password' => 'short', 'password_confirm' => 'short']);
check(str_contains($r['body'], 'at least 10 characters'), 'weak password rejected');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email' => 'owner@example.test',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2027']);
check(str_contains($r['body'], 'do not match'), 'mismatched confirmation rejected');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email' => 'not-an-email',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check(str_contains($r['body'], 'not a valid email'), 'invalid email rejected');
check(str_contains($r['body'], 'value="Thabo Test"'), 'form keeps what was typed after an error');
$sidBefore = $owner->cookie('moroka_sid');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email' => 'Owner@Example.test',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 200 && str_contains($r['body'], 'Good '), 'owner account created and signed in', snippet($r['body']));
check($owner->cookie('moroka_sid') !== $sidBefore, 'session ID changes on sign-in (no session fixation)');
preg_match('/<code class="secret">([A-Z0-9-]+)<\/code>/', $r['body'], $m);
$recoveryCode = $m[1] ?? '';
check(preg_match('/^[A-Z0-9]{5}(-[A-Z0-9]{5}){3}$/', $recoveryCode) === 1, 'recovery code shown once after setup', $recoveryCode);
check(one('SELECT email FROM users WHERE user_id = 1') === 'owner@example.test', 'email stored in lower case');
check(!str_contains((string)one('SELECT recovery_hash FROM users WHERE user_id = 1'), $recoveryCode), 'recovery code stored only as a hash');
$r = $owner->get('index.php');
check(!str_contains($r['body'], $recoveryCode), 'recovery code is not shown a second time');
$attacker = new Client($base);
$attacker->get('index.php?page=login');
$r = $attacker->get('index.php?page=setup');
check($r['status'] === 302, 'setup cannot be used again once an owner exists');
$r = $attacker->post('index.php?page=setup', ['full_name' => 'Evil', 'email' => 'evil@example.test',
    'password' => 'EvilPass#2026', 'password_confirm' => 'EvilPass#2026'], false);
check((int)one("SELECT COUNT(*) FROM users WHERE email = 'evil@example.test'") === 0, 'second owner cannot be created through setup');

section('Automatic daily backup (runs after the first signed-in page)');
check(count(list_backups($cfg)) === 1, 'a backup was created automatically', (string)count(list_backups($cfg)));
$restoreStatus = json_decode((string)(status_get($db, 'restore_test')['value'] ?? ''), true);
check(!empty($restoreStatus['ok']), 'automatic restore test passed', (string)($restoreStatus['message'] ?? 'none'));
$owner->get('index.php');
check(count(list_backups($cfg)) === 1, 'no second backup until the interval has passed');

section('Access control');
$anon = new Client($base);
foreach (['index.php?page=customers', 'index.php?page=print&type=invoice&id=1', 'index.php?page=proof&id=1',
             'index.php?page=backup_download&file=x.zip', 'index.php?page=settings'] as $p) {
    $r = $anon->get($p);
    check($r['status'] === 302 && str_contains((string)$r['location'], 'page=login'), "signed-out request blocked: {$p}");
}
$r = $anon->get('includes/functions.php');
check(trim($r['body']) === '', 'opening an includes/ file directly outputs nothing');
$r = $anon->get('pages/settings.php');
check(trim($r['body']) === '', 'opening a pages/ file directly outputs nothing');
$r = $anon->get('cron.php');
check($r['status'] === 404, 'cron.php without key returns 404');
$r = $anon->get('cron.php?key=' . str_repeat('0', 40));
check($r['status'] === 404, 'cron.php with wrong key returns 404');
$r = $anon->get('bin/restore.php');
check($r['status'] === 404 && trim($r['body']) === '', 'bin/restore.php refuses to run from the web');
$r = $anon->get('tests/run.php');
check($r['status'] === 404, 'test runner refuses to run from the web');
$r = $owner->get('index.php?page=logout');
check($r['status'] === 302 && $owner->get('index.php')['status'] === 200, 'GET logout does nothing (logout needs POST + CSRF, so other sites cannot sign you out)');

section('Customers: validation, XSS and search');
$owner->get('index.php?page=customer_new');
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => '', 'phone' => '']);
check(str_contains($r['body'], 'Customer name is required'), 'empty name rejected');
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => 'Jane Test', 'email' => 'jane@']);
check(str_contains($r['body'], 'not a valid email'), 'bad email rejected');
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => 'Jane Test', 'phone' => 'call me']);
check(str_contains($r['body'], 'may only contain digits'), 'bad phone rejected');
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => str_repeat('x', 151)]);
check(str_contains($r['body'], '150 characters or fewer'), 'overlong name rejected');
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => ['array']]);
check($r['status'] === 200 && str_contains($r['body'], 'Customer name is required'), 'array instead of text handled safely');
$xss = '<script>alert(1)</script> Sipho "Test"';
$r = $owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => $xss,
    'phone' => '011 555 0101', 'email' => 'sipho@example.test', 'address' => '1 Test Street, Testville']);
check(str_contains($r['body'], 'Customer added'), 'customer created', snippet($r['body']));
check(!str_contains($r['body'], '<script>alert(1)</script>') && str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'),
    'customer name with HTML is shown escaped (no XSS)');
$owner->post('index.php?page=customer_new', ['action' => 'customer_save', 'customer_name' => 'Lerato Demo', 'phone' => '+27 82 000 0000']);
$c1 = (int)one("SELECT customer_id FROM customers WHERE email = 'sipho@example.test'");
$c2 = (int)one("SELECT customer_id FROM customers WHERE customer_name = 'Lerato Demo'");
$r = $owner->get('index.php?page=customers&q=' . rawurlencode("' OR 1=1 --"));
check($r['status'] === 200 && str_contains($r['body'], 'No customers match'), 'SQL injection text in search finds nothing and causes no error');
$r = $owner->get('index.php?page=customers&q=%25');
check(str_contains($r['body'], 'No customers match'), '% in search is treated as a normal character');
$r = $owner->get('index.php?page=customers&q=Lerato');
check(str_contains($r['body'], 'Lerato Demo') && !str_contains($r['body'], 'Sipho'), 'search finds the right customer');

section('Customers: editing');
$r = $owner->get("index.php?page=customer_edit&id={$c2}");
check(str_contains($r['body'], 'value="Lerato Demo"'), 'edit screen loads existing details');
$r = $owner->post("index.php?page=customer_edit&id={$c2}", ['action' => 'customer_save', 'customer_id' => $c2,
    'customer_name' => 'Lerato Demo-Updated', 'phone' => '012 345 6789', 'notes' => 'Prefers WhatsApp']);
check(str_contains($r['body'], 'Customer updated') && one('SELECT customer_name FROM customers WHERE customer_id = ?', [$c2]) === 'Lerato Demo-Updated',
    'customer updated');
$r = $owner->post('index.php?page=customer_edit&id=999', ['action' => 'customer_save', 'customer_id' => 999, 'customer_name' => 'Ghost']);
check(str_contains($r['body'], 'Customer not found') && (int)one("SELECT COUNT(*) FROM customers WHERE customer_name = 'Ghost'") === 0,
    'editing a customer that does not exist is refused');
$r = $owner->get('index.php?page=customer_edit&id=999');
check(str_contains($r['body'], 'Customer not found'), 'edit screen handles a missing customer');

section('Jobs: create, edit, status updates');
$owner->get('index.php?page=job_new');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c1, 'description' => 'Burst geyser pipe',
    'status' => 'Done', 'source_channel' => 'WhatsApp']);
check(str_contains($r['body'], 'Choose a valid job status'), 'invalid status rejected');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => 999, 'description' => 'Burst geyser pipe']);
check(str_contains($r['body'], 'Choose a valid customer'), 'non-existent customer rejected');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c1, 'description' => 'Burst geyser pipe',
    'scheduled_date' => '2026-13-01']);
check(str_contains($r['body'], 'Scheduled date is not a valid date'), 'invalid date rejected');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c1, 'description' => 'Burst geyser pipe',
    'job_address' => '1 Test Street', 'scheduled_date' => $today, 'status' => 'Pending', 'source_channel' => 'WhatsApp']);
check(str_contains($r['body'], "JOB-{$year}-0001 created"), 'job created with reference JOB-YYYY-0001', snippet($r['body']));
$owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c2, 'description' => 'Leaking tap', 'status' => 'Pending',
    'source_channel' => 'Phone call']);
$j1 = (int)one("SELECT job_id FROM jobs WHERE job_reference = ?", ["JOB-{$year}-0001"]);
$j2 = (int)one("SELECT job_id FROM jobs WHERE job_reference = ?", ["JOB-{$year}-0002"]);
check($j2 > 0, 'second job gets JOB-YYYY-0002');
$owner->get('index.php?page=jobs');
$r = $owner->post('index.php?page=jobs', ['action' => 'job_status', 'job_id' => $j1, 'status' => 'Completed']);
check(str_contains($r['body'], 'is now Completed') && one('SELECT status FROM jobs WHERE job_id = ?', [$j1]) === 'Completed',
    'job marked Completed from the jobs list');
$r = $owner->post('index.php?page=jobs', ['action' => 'job_status', 'job_id' => $j1, 'status' => 'Finished']);
check(str_contains($r['body'], 'Choose a valid job status') && one('SELECT status FROM jobs WHERE job_id = ?', [$j1]) === 'Completed',
    'invalid quick status refused');
$r = $owner->get('index.php?page=jobs&status=open');
check(str_contains($r['body'], "JOB-{$year}-0002") && !str_contains($r['body'], "<b>JOB-{$year}-0001</b>"), 'Open filter hides completed jobs');
$r = $owner->get("index.php?page=job_edit&id={$j2}");
check(str_contains($r['body'], 'Leaking tap'), 'job edit screen loads');
$r = $owner->post("index.php?page=job_edit&id={$j2}", ['action' => 'job_save', 'job_id' => $j2, 'customer_id' => $c2,
    'description' => 'Leaking kitchen tap - replace washer', 'status' => 'In Progress', 'source_channel' => 'Phone call', 'scheduled_date' => $today]);
check(str_contains($r['body'], 'Job updated') && one('SELECT status FROM jobs WHERE job_id = ?', [$j2]) === 'In Progress'
    && one('SELECT description FROM jobs WHERE job_id = ?', [$j2]) === 'Leaking kitchen tap - replace washer', 'job edited (description + status)');
check(one('SELECT job_reference FROM jobs WHERE job_id = ?', [$j2]) === "JOB-{$year}-0002", 'editing keeps the job reference');

section('Business settings and reference prefixes');
$owner->get('index.php?page=settings');
$settingsBase = ['action' => 'settings_save', 'business_name' => 'Moroka Plumbing', 'tagline' => 'Professional Plumbing Services',
    'contact_phone' => '000 000 0000', 'business_email' => '', 'business_address' => '', 'bank_name' => 'Example Bank',
    'account_name' => 'Moroka Plumbing', 'account_number' => '0000000000', 'payment_terms' => 'Payment due upon receipt.',
    'footer_text' => 'Thank you.', 'quotation_prefix' => 'QT', 'invoice_prefix' => 'INV'];
$r = $owner->post('index.php?page=settings', ['quotation_prefix' => 'QT%'] + $settingsBase);
check(str_contains($r['body'], 'Quotation prefix may only use'), 'unsafe prefix rejected');
$r = $owner->post('index.php?page=settings', ['invoice_prefix' => 'QT'] + $settingsBase);
check(str_contains($r['body'], 'must be different'), 'identical prefixes rejected');
$r = $owner->post('index.php?page=settings', ['account_number' => '12ab'] + $settingsBase);
check(str_contains($r['body'], 'Account number may only contain digits'), 'bad account number rejected');
$r = $owner->post('index.php?page=settings', ['quotation_prefix' => 'qt'] + $settingsBase);
check(str_contains($r['body'], 'Business settings saved') && one('SELECT quotation_prefix FROM business_settings') === 'QT',
    'settings saved, prefix upper-cased', snippet($r['body']));

section('Quotations and invoices use the configured prefixes');
$owner->get('index.php?page=quote_new');
$doc = fn(array $over = []) => $over + ['action' => 'document_create', 'doc_type' => 'quotation', 'customer_id' => $c1, 'job_id' => $j1,
    'issue_date' => $today, 'valid_until' => '', 'item_description' => ['Replace geyser valve', 'Labour'],
    'item_qty' => ['1', '2.5'], 'item_price' => ['850.00', '420'], 'notes' => ''];
$r = $owner->post('index.php?page=quote_new', $doc(['item_description' => [''], 'item_qty' => ['1'], 'item_price' => ['0']]));
check(str_contains($r['body'], 'Add at least one line item'), 'document without items rejected');
$r = $owner->post('index.php?page=quote_new', $doc(['item_qty' => ['1', '-2']]));
check(str_contains($r['body'], 'Line 2 quantity'), 'negative quantity rejected');
$r = $owner->post('index.php?page=quote_new', $doc(['item_price' => ['850.001', '420']]));
check(str_contains($r['body'], 'Line 1 unit price'), 'price with 3 decimals rejected');
check(str_contains($r['body'], 'value="Replace geyser valve"') && str_contains($r['body'], 'value="Labour"'), 'line items kept after an error');
$r = $owner->post('index.php?page=quote_new', $doc(['job_id' => $j2]));
check(str_contains($r['body'], 'belongs to a different customer'), "job from another customer can't be linked");
$r = $owner->post('index.php?page=quote_new', $doc(['valid_until' => $yesterday]));
check(str_contains($r['body'], 'cannot be before the issue date'), 'valid-until before issue date rejected');
$r = $owner->post('index.php?page=quote_new', $doc());
check(str_contains($r['body'], "QT-{$year}-0001") && str_contains($r['body'], 'R 1,900.00'), 'quotation QT-YYYY-0001 created, total R 1,900.00', snippet($r['body']));
check(str_contains($r['body'], 'data-print') && !str_contains($r['body'], 'onclick'), 'print page uses no inline JavaScript');
$q1 = (int)one('SELECT quotation_id FROM quotations WHERE quotation_number = ?', ["QT-{$year}-0001"]);
$owner->get('index.php?page=invoice_new');
$r = $owner->post('index.php?page=invoice_new', $doc(['doc_type' => 'invoice', 'job_id' => '', 'due_date' => $yesterday, 'issue_date' => $yesterday,
    'item_description' => ['Emergency call-out'], 'item_qty' => ['1'], 'item_price' => ['1000']]));
check(str_contains($r['body'], "INV-{$year}-0001"), 'invoice INV-YYYY-0001 created with the invoice prefix', snippet($r['body']));
$i1 = (int)one('SELECT invoice_id FROM invoices WHERE invoice_number = ?', ["INV-{$year}-0001"]);
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i1]) === 'Overdue', 'invoice already past its due date is Overdue immediately');
$r = $owner->get('index.php?page=print&type=invoice&id=999999');
check($r['status'] === 404, 'missing document returns 404');
$r = $owner->get('index.php?page=print&type=invoice&id=' . $i1);
check(str_contains($r['body'], 'Example Bank') && str_contains($r['body'], '0000000000'), 'invoice shows the settings bank details');

section('Overdue invoices are detected automatically');
$owner->get('index.php?page=invoice_new');
$owner->post('index.php?page=invoice_new', $doc(['doc_type' => 'invoice', 'job_id' => '', 'due_date' => $today,
    'item_description' => ['Drain unblocking'], 'item_qty' => ['1'], 'item_price' => ['600']]));
$i2 = (int)one('SELECT invoice_id FROM invoices WHERE invoice_number = ?', ["INV-{$year}-0002"]);
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i2]) === 'Issued', 'invoice due today is Issued');
$db->prepare('UPDATE invoices SET due_date = ? WHERE invoice_id = ?')->execute([$yesterday, $i2]); // time passes
$r = $owner->get('index.php?page=invoices');
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i2]) === 'Overdue', 'next page load marks it Overdue');
check(preg_match('/data-invoice="INV-' . $year . '-0002">Overdue</', $r['body']) === 1, 'invoice list shows Overdue');
$r = $owner->get('index.php');
check(str_contains($r['body'], '2 overdue invoice(s)'), 'dashboard counts overdue invoices');

section('Quotation workflow: accept, convert, lock');
$owner->get('index.php?page=quotations');
$r = $owner->post('index.php?page=quotations', ['action' => 'convert_quote', 'quotation_id' => $q1]);
check(str_contains($r['body'], 'Only accepted quotations'), 'quotation must be accepted before converting');
$r = $owner->post('index.php?page=quotations', ['action' => 'quote_status', 'quotation_id' => $q1, 'status' => 'Converted']);
check(str_contains($r['body'], 'Choose a valid quotation status'), "status can't be forced to Converted");
$owner->post('index.php?page=quotations', ['action' => 'quote_status', 'quotation_id' => $q1, 'status' => 'Accepted']);
$owner->get('index.php?page=quotations');
$r = $owner->post('index.php?page=quotations', ['action' => 'convert_quote', 'quotation_id' => $q1]);
check(str_contains($r['body'], "INV-{$year}-0003") && str_contains($r['body'], 'Upon receipt'), 'converted to INV-YYYY-0003, due upon receipt', snippet($r['body']));
$i3 = (int)one('SELECT invoice_id FROM invoices WHERE invoice_number = ?', ["INV-{$year}-0003"]);
check((int)one('SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ?', [$i3]) === 2, 'both line items copied');
$owner->get('index.php?page=quotations');
$r = $owner->post('index.php?page=quotations', ['action' => 'quote_status', 'quotation_id' => $q1, 'status' => 'Sent']);
check(str_contains($r['body'], 'already been converted') && one('SELECT status FROM quotations WHERE quotation_id = ?', [$q1]) === 'Converted',
    'converted quotation is locked');
$r = $owner->post('index.php?page=quotations', ['action' => 'convert_quote', 'quotation_id' => $q1]);
check((int)one('SELECT COUNT(*) FROM invoices WHERE quotation_id = ?', [$q1]) === 1, 'cannot convert the same quotation twice');
$r = $owner->get('index.php?page=documents');
check(substr_count($r['body'], 'Open document') === 4, 'document archive lists 1 quotation + 3 invoices with working links');

section('Payments: validation and balances');
$owner->get('index.php?page=payments');
$pay = fn(array $over = []) => $over + ['action' => 'payment_save', 'invoice_id' => $i1, 'amount' => '400', 'payment_date' => $today,
    'payment_method' => 'EFT', 'reference' => "INV-{$year}-0001", 'notes' => ''];
$r = $owner->post('index.php?page=payments', $pay(['amount' => '1000.01']));
check(str_contains($r['body'], 'more than the outstanding balance'), 'overpayment rejected');
$r = $owner->post('index.php?page=payments', $pay(['amount' => '0']));
check(str_contains($r['body'], 'Amount received must be between'), 'zero payment rejected');
$r = $owner->post('index.php?page=payments', $pay(['amount' => '10.555']));
check(str_contains($r['body'], 'at most 2 decimal places'), '3-decimal amount rejected');
$r = $owner->post('index.php?page=payments', $pay(['payment_date' => date('Y-m-d', strtotime('+2 days'))]));
check(str_contains($r['body'], 'cannot be in the future'), 'future payment date rejected');
$r = $owner->post('index.php?page=payments', $pay(['payment_method' => 'Bitcoin']));
check(str_contains($r['body'], 'Choose a valid payment method'), 'unknown payment method rejected');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => 999]));
check(str_contains($r['body'], 'Choose a valid invoice'), 'unknown invoice rejected');
check((int)one('SELECT COUNT(*) FROM payments') === 0, 'no payment saved by any rejected attempt');
$r = $owner->post('index.php?page=payments', $pay());
check(str_contains($r['body'], 'Payment of R 400.00 recorded'), 'part payment recorded', snippet($r['body']));
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i1]) === 'Overdue' && (float)one('SELECT balance_due FROM invoices WHERE invoice_id = ?', [$i1]) === 600.0,
    'part-paid overdue invoice stays Overdue with R 600 balance');
$owner->post('index.php?page=payments', $pay(['amount' => '600']));
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i1]) === 'Paid' && (float)one('SELECT balance_due FROM invoices WHERE invoice_id = ?', [$i1]) === 0.0,
    'fully paid invoice is Paid with zero balance');
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['amount' => '1']));
check(str_contains($r['body'], 'Choose a valid invoice') || str_contains($r['body'], 'already fully paid'), 'paying a fully paid invoice is refused');
$owner->get('index.php?page=payments');
$owner->post('index.php?page=payments', $pay(['invoice_id' => $i3, 'amount' => '0.10']));
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$i3]) === 'Partially Paid', 'small payment marks Partially Paid');
check((float)one('SELECT balance_due FROM invoices WHERE invoice_id = ?', [$i3]) === 1899.9, 'cent-accurate balance (R 1,899.90)');

section('Proof of payment uploads');
$proofDir = $cfg['storage_path'] . '/proofs';
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, 'shell.php.png', "<?php system(\$_GET['c']); ?>", 'image/png')]);
check(str_contains($r['body'], 'must be a PDF, JPG or PNG'), 'PHP code disguised as .png rejected', snippet($r['body']));
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, 'page.pdf', '<html><script>alert(1)</script></html>', 'application/pdf')]);
check(str_contains($r['body'], 'must be a PDF, JPG or PNG'), 'HTML disguised as .pdf rejected');
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, 'broken.png', "\x89PNG\r\n\x1a\n" . str_repeat("\0", 40), 'image/png')]);
check(str_contains($r['body'], 'damaged') || str_contains($r['body'], 'must be a PDF, JPG or PNG'), 'corrupt image rejected', snippet($r['body']));
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, 'big.pdf', '%PDF-1.4' . str_repeat('A', 5 * 1024 * 1024 + 10), 'application/pdf')]);
check(str_contains($r['body'], '5 MB or smaller'), 'file over 5 MB rejected', snippet($r['body']));
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, 'huge.pdf', '%PDF-1.4' . str_repeat('A', 9 * 1024 * 1024), 'application/pdf')]);
check($r['status'] === 413, 'upload larger than the server limit gives a clear 413 message');
check((int)one('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$i2]) === 0, 'no payment saved by rejected uploads');
check(count(glob($proofDir . '/*.{pdf,png,jpg}', GLOB_BRACE) ?: []) === 0, 'no files left behind by rejected uploads');
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', $pay(['invoice_id' => $i2, 'amount' => '100']), true,
    ['proof' => upload($tmp, '../../evil name<>.png', $PNG, 'text/html')]);
check(str_contains($r['body'], 'recorded') && str_contains($r['body'], 'View proof of payment'), 'valid PNG proof accepted', snippet($r['body']));
$p1 = (int)one('SELECT payment_id FROM payments WHERE invoice_id = ? ORDER BY payment_id DESC', [$i2]);
$stored = (string)one('SELECT proof_file FROM payments WHERE payment_id = ?', [$p1]);
check(preg_match('/^[a-f0-9]{32}\.png$/', $stored) === 1 && is_file($proofDir . '/' . $stored), 'stored under a random name, outside the web folder', $stored);
check(one('SELECT proof_name FROM payments WHERE payment_id = ?', [$p1]) === 'evil name.png', 'path and unsafe characters stripped from the original name');
$r = $owner->get('index.php?page=proof&id=' . $p1);
check($r['status'] === 200 && $r['body'] === $PNG, 'signed-in user can view the proof');
check(($r['headers']['content-type'][0] ?? '') === 'image/png' && ($r['headers']['x-content-type-options'][0] ?? '') === 'nosniff'
    && str_contains($r['headers']['content-security-policy'][0] ?? '', 'sandbox'), 'proof served with fixed type, nosniff and sandbox');
$r = $anon->get('index.php?page=proof&id=' . $p1);
check($r['status'] === 302, 'signed-out visitor cannot view the proof');
$r = $owner->get('index.php?page=proof&id=999');
check($r['status'] === 404, 'missing proof returns 404');
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', ['action' => 'payment_proof', 'payment_id' => $p1], true,
    ['proof' => upload($tmp, 'statement.pdf', $PDF, 'application/pdf')]);
check(str_contains($r['body'], 'Proof of payment saved'), 'proof replaced with a PDF', snippet($r['body']));
clearstatcache();
check(!is_file($proofDir . '/' . $stored), 'old proof file deleted when replaced');
$r = $owner->get('index.php?page=proof&id=' . $p1);
check(($r['headers']['content-type'][0] ?? '') === 'application/pdf' && str_contains($r['headers']['content-disposition'][0] ?? '', 'attachment'),
    'PDF proof is downloaded, not opened inline');
$pAttach = (int)one('SELECT payment_id FROM payments WHERE invoice_id = ? ORDER BY payment_id', [$i1]);
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', ['action' => 'payment_proof', 'payment_id' => $pAttach], true,
    ['proof' => upload($tmp, 'eft.png', $PNG, 'image/png')]);
check(str_contains($r['body'], 'Proof of payment saved') && one('SELECT proof_file FROM payments WHERE payment_id = ?', [$pAttach]) !== null,
    'proof attached to an earlier payment');

section('Team accounts: roles and deactivation');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email' => 'OWNER@example.test',
    'password' => 'StaffPass#2026', 'role' => 'admin']);
check(str_contains($r['body'], 'already exists'), 'duplicate email rejected (any letter case)');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email' => 'staff@example.test',
    'password' => 'StaffPass#2026', 'role' => 'superadmin']);
check(str_contains($r['body'], 'Choose a valid role'), 'invalid role rejected');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email' => 'staff@example.test',
    'password' => 'StaffPass#2026', 'role' => 'admin']);
check(str_contains($r['body'], 'Account created for Ayanda Staff'), 'staff account created');
$staffId = (int)one("SELECT user_id FROM users WHERE email = 'staff@example.test'");

$staff = new Client($base);
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Good '), 'staff can sign in');
check(!str_contains($r['body'], 'page=settings') && !str_contains($r['body'], 'page=users'), 'staff menu has no owner pages');
foreach (['settings', 'users', 'backup'] as $p) {
    $r = $staff->get("index.php?page={$p}");
    check($r['status'] === 403, "staff blocked from {$p} page (403)");
}
$r = $staff->get('index.php?page=backup_download&file=x.zip');
check($r['status'] === 403, 'staff blocked from downloading backups');
$r = $staff->post('index.php', ['action' => 'settings_save', 'quotation_prefix' => 'HACK', 'invoice_prefix' => 'HAX', 'business_name' => 'Hacked']);
check($r['status'] === 403 && one('SELECT business_name FROM business_settings') === 'Moroka Plumbing', 'staff cannot change settings by posting directly');
$r = $staff->post('index.php', ['action' => 'user_save', 'full_name' => 'Sneaky', 'email' => 'sneaky@example.test', 'password' => 'Sneaky#20260', 'role' => 'owner']);
check($r['status'] === 403 && (int)one("SELECT COUNT(*) FROM users WHERE email = 'sneaky@example.test'") === 0, 'staff cannot create accounts');
$r = $staff->post('index.php', ['action' => 'backup_create']);
check($r['status'] === 403, 'staff cannot start backups');
$r = $staff->post('index.php', ['action' => 'user_toggle', 'user_id' => 1, 'active' => '0']);
check($r['status'] === 403 && (int)one('SELECT is_active FROM users WHERE user_id = 1') === 1, 'staff cannot deactivate the owner');
$r = $staff->get('index.php?page=customers');
check($r['status'] === 200, 'staff can still do daily work (customers)');

$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => 1, 'active' => '0']);
check(str_contains($r['body'], 'cannot deactivate your own account'), 'owner cannot deactivate themselves');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $staffId, 'active' => '0']);
check(str_contains($r['body'], 'has been deactivated'), 'owner deactivates staff');
$r = $staff->get('index.php?page=customers');
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=login'), 'deactivated staff is signed out on their very next click');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'deactivated staff cannot sign in');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $staffId, 'active' => '1']);
check(str_contains($r['body'], 'can sign in again'), 'owner reactivates staff');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Good '), 'reactivated staff can sign in again');
// A second owner.
$owner->get('index.php?page=users');
$owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Second Owner', 'email' => 'owner2@example.test',
    'password' => 'Owner2Pass#2026', 'role' => 'owner']);
$owner2Id = (int)one("SELECT user_id FROM users WHERE email = 'owner2@example.test'");
$owner2 = new Client($base);
$owner2->get('index.php?page=login');
$r = $owner2->post('index.php?page=login', ['email' => 'owner2@example.test', 'password' => 'Owner2Pass#2026']);
check(str_contains($r['body'], 'page=users'), 'second owner signs in and sees owner pages');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $owner2Id, 'active' => '0']);
check(str_contains($r['body'], 'has been deactivated'), 'one owner can deactivate another owner');
check($owner2->get('index.php?page=users')['status'] === 302, 'deactivated owner is signed out immediately');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $owner2Id, 'active' => '0']);
check(str_contains($r['body'], 'at least one active owner') && (int)one('SELECT is_active FROM users WHERE user_id = 1') === 1,
    'last-active-owner rule holds');
// Role changes take effect on the next click.
$db->exec("UPDATE users SET role = 'owner' WHERE user_id = {$staffId}");
check($staff->get('index.php?page=users')['status'] === 200, 'promotion takes effect on the next click');
$db->exec("UPDATE users SET role = 'admin' WHERE user_id = {$staffId}");
check($staff->get('index.php?page=users')['status'] === 403, 'demotion takes effect on the next click');

section('Sign-in rate limiting');
$bad = new Client($base);
$bad->get('index.php?page=login');
for ($i = 0; $i < 5; $i++) {
    $r = $bad->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'wrong-password-' . $i]);
}
check(str_contains($r['body'], 'Email or password is incorrect'), 'first 5 wrong passwords get the normal message');
$r = $bad->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Too many failed sign-in attempts'), '6th attempt blocked for 15 minutes, even with the right password');
$r = $bad->post('index.php?page=login', ['email' => 'nobody@example.test', 'password' => 'whatever-123']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'unknown email gets the same message (no account discovery)');
check((int)one('SELECT COUNT(*) FROM login_attempts WHERE throttle_key LIKE ?', ['%@%']) === 0, 'attempt log stores hashes, not email addresses');
$db->exec('DELETE FROM login_attempts');
$bad->get('index.php?page=login');
$r = $bad->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Good '), 'after the lockout window, correct password works');

section('Password recovery: one-time reset links (staff)');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'reset_link', 'user_id' => $staffId]);
preg_match('#<code class="secret">(http[^<]+)</code>#', $r['body'], $m);
$link = html_entity_decode($m[1] ?? '');
check(str_contains($link, 'page=reset&token='), 'owner gets a one-time reset link', $link);
$token = substr($link, strpos($link, 'token=') + 6);
check(one('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [$token]) == 0
    && (int)one('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)]) === 1, 'only a hash of the token is stored');
$visitor = new Client($base);
$r = $visitor->get('index.php?page=reset&token=' . $token);
check(str_contains($r['body'], 'Setting a new password for <b>Ayanda Staff</b>'), 'reset link opens for the right person');
$r = $visitor->post('index.php?page=reset&token=' . $token, ['password' => 'NewStaffPass#1', 'password_confirm' => 'NewStaffPass#2']);
check(str_contains($r['body'], 'do not match'), 'mismatched new passwords rejected');
$r = $visitor->post('index.php?page=reset&token=' . $token, ['password' => 'NewStaffPass#1', 'password_confirm' => 'NewStaffPass#1']);
check(str_contains($r['body'], 'Your new password is set'), 'new password saved through the link', snippet($r['body']));
$r = $staff->get('index.php?page=customers');
check($r['status'] === 302, "staff's existing session is signed out after the reset");
$r = $visitor->get('index.php?page=reset&token=' . $token);
check(str_contains($r['body'], 'invalid, has already been used'), 'reset link cannot be used twice');
$r = $visitor->post('index.php?page=reset&token=' . $token, ['password' => 'Hijack#123456', 'password_confirm' => 'Hijack#123456']);
check(str_contains($r['body'], 'invalid, has already been used'), 'reused link cannot set a password');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'old password no longer works');
$r = $staff->post('index.php?page=login', ['email' => 'staff@example.test', 'password' => 'NewStaffPass#1']);
check(str_contains($r['body'], 'Good '), 'new password works');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'reset_link', 'user_id' => $staffId]);
preg_match('#token=([a-f0-9]{64})#', $r['body'], $m);
$db->prepare('UPDATE password_resets SET expires_at = ? WHERE user_id = ?')->execute([time() - 1, $staffId]);
$r = $visitor->get('index.php?page=reset&token=' . ($m[1] ?? ''));
check(str_contains($r['body'], 'invalid, has already been used, or has expired'), 'expired link refused');
$r = $visitor->get('index.php?page=reset&token=' . str_repeat('a', 64));
check(str_contains($r['body'], 'invalid'), 'made-up token refused');
$r = $visitor->get('index.php?page=reset&token=%3Cscript%3E');
check(!str_contains($r['body'], '<script>'), 'token in URL is never echoed unescaped');
$r = $owner->post('index.php?page=users', ['action' => 'reset_link', 'user_id' => 1]);
check(str_contains($r['body'], 'Change your own password in My account'), 'owner is pointed to My account for their own password');

section('Password recovery: owner recovery code');
$lost = new Client($base);
$lost->get('index.php?page=forgot');
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@example.test', 'recovery_code' => 'AAAAA-AAAAA-AAAAA-AAAAA',
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'do not match'), 'wrong recovery code refused');
$r = $lost->post('index.php?page=forgot', ['email' => 'staff@example.test', 'recovery_code' => $recoveryCode,
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'do not match'), "owner's code does not work for another account");
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@example.test', 'recovery_code' => strtolower(str_replace('-', ' ', $recoveryCode)),
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'Your password has been changed'), 'correct recovery code resets the password (spacing/case tolerant)', snippet($r['body']));
preg_match('/<code class="secret">([A-Z0-9-]+)<\/code>/', $r['body'], $m);
$newCode = $m[1] ?? '';
check($newCode !== '' && $newCode !== $recoveryCode, 'a new recovery code is issued and shown once');
$r = $owner->get('index.php');
check($r['status'] === 302, "owner's old session is signed out after recovery");
$lost->get('index.php?page=forgot');
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@example.test', 'recovery_code' => $recoveryCode,
    'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
check(str_contains($r['body'], 'do not match'), 'old recovery code no longer works');
for ($i = 0; $i < 4; $i++) {
    $r = $lost->post('index.php?page=forgot', ['email' => 'owner@example.test', 'recovery_code' => 'WRONG-CODE' . $i,
        'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
}
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@example.test', 'recovery_code' => $newCode,
    'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
check(str_contains($r['body'], 'Too many attempts'), 'recovery code guessing is rate limited');
$db->exec('DELETE FROM login_attempts');
$owner = new Client($base);
$owner->get('index.php?page=login');
$r = $owner->post('index.php?page=login', ['email' => 'owner@example.test', 'password' => 'Recovered#2026']);
check(str_contains($r['body'], 'Good '), 'owner signs in with the recovered password');

section('My account: change password and recovery code');
$owner->get('index.php?page=account');
$r = $owner->post('index.php?page=account', ['action' => 'account_password', 'current_password' => 'wrong',
    'password' => 'Changed#20266', 'password_confirm' => 'Changed#20266']);
check(str_contains($r['body'], 'current password is incorrect'), 'wrong current password refused');
$otherDevice = new Client($base);
$otherDevice->get('index.php?page=login');
$otherDevice->post('index.php?page=login', ['email' => 'owner@example.test', 'password' => 'Recovered#2026']);
$r = $owner->post('index.php?page=account', ['action' => 'account_password', 'current_password' => 'Recovered#2026',
    'password' => 'Changed#20266', 'password_confirm' => 'Changed#20266']);
check(str_contains($r['body'], 'Your password has been changed'), 'password changed');
check($owner->get('index.php')['status'] === 200, 'this device stays signed in');
check($otherDevice->get('index.php')['status'] === 302, 'other devices are signed out');
$owner->get('index.php?page=account');
$r = $owner->post('index.php?page=account', ['action' => 'recovery_regenerate', 'current_password' => 'Changed#20266']);
check(preg_match('/<code class="secret">[A-Z0-9-]{23}<\/code>/', $r['body']) === 1, 'owner can create a new recovery code');
$r = $staff->post('index.php?page=account', ['action' => 'recovery_regenerate', 'current_password' => 'NewStaffPass#1']);
check($r['status'] === 403, 'recovery codes are for owners only');

section('Backups: manual, download, restore test, tamper detection');
$owner->get('index.php?page=backup');
$r = $owner->post('index.php?page=backup', ['action' => 'backup_create']);
check(str_contains($r['body'], 'Backup created') && str_contains($r['body'], 'all match'), 'manual backup + restore test pass', snippet($r['body']));
$backups = list_backups($cfg);
$newest = $backups[0]['name'];
$zip = new ZipArchive();
$zip->open($cfg['storage_path'] . '/backups/' . $newest);
$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
$proofCount = (int)one('SELECT COUNT(*) FROM payments WHERE proof_file IS NOT NULL');
check(is_array($manifest) && count($manifest['files']) === $proofCount && $proofCount === 2, 'backup includes every proof-of-payment file', (string)$proofCount);
check($zip->getFromName('database.sql') !== false && str_contains((string)$zip->getFromName('database.sql'), 'Lerato Demo-Updated'), 'backup contains the database');
check(!str_contains((string)$zip->getFromName('database.sql'), (string)one('SELECT token_hash FROM password_resets LIMIT 1') ?: 'no-token'),
    'reset tokens are not copied into backups');
$zip->close();
$r = $owner->get('index.php?page=backup_download&file=' . rawurlencode($newest));
check($r['status'] === 200 && str_starts_with($r['body'], "PK") && str_contains($r['headers']['content-disposition'][0] ?? '', 'attachment'),
    'owner can download the backup');
foreach (['../config.php', '..%2F..%2Fconfig.php', 'moroka-backup-20260101-000000-zzzzzz.zip', '/etc/passwd'] as $evil) {
    $r = $owner->get('index.php?page=backup_download&file=' . $evil);
    check($r['status'] === 404, "path traversal / unknown file refused: {$evil}");
}
// Tamper with a copy of the newest backup: the restore test must notice.
$tampered = 'moroka-backup-' . date('Ymd-His', time() + 3600) . '-ffffff.zip';
copy($cfg['storage_path'] . '/backups/' . $newest, $cfg['storage_path'] . '/backups/' . $tampered);
$zip->open($cfg['storage_path'] . '/backups/' . $tampered);
$zip->addFromString('database.sql', str_replace('Lerato Demo-Updated', 'Lerato Hacked', (string)$zip->getFromName('database.sql')));
$zip->close();
$owner->get('index.php?page=backup');
$r = $owner->post('index.php?page=backup', ['action' => 'restore_test']);
check(str_contains($r['body'], 'Restore test FAILED') && str_contains($r['body'], 'damaged'), 'tampered backup detected by checksum', snippet($r['body']));
// Same change with a matching file checksum: caught by the per-table data checksums instead.
$zip->open($cfg['storage_path'] . '/backups/' . $tampered);
$sql = (string)$zip->getFromName('database.sql');
$m2 = json_decode((string)$zip->getFromName('manifest.json'), true);
$m2['sql_sha256'] = hash('sha256', $sql);
$zip->addFromString('manifest.json', json_encode($m2));
$zip->close();
$r = $owner->post('index.php?page=backup', ['action' => 'restore_test']);
check(str_contains($r['body'], 'Restore test FAILED') && str_contains($r['body'], 'customers'), 'changed data detected table by table', snippet($r['body']));
unlink($cfg['storage_path'] . '/backups/' . $tampered);
$r = $owner->post('index.php?page=backup', ['action' => 'restore_test']);
check(str_contains($r['body'], 'all match'), 'restore test passes again on a good backup');
$r = $owner->get('index.php?page=backup');
check(str_contains($r['body'], 'Last restore test:') && str_contains($r['body'], 'alert success'), 'backup page shows the last results');

section('Scheduled backups: cron endpoint, interval and pruning');
$before = count(list_backups($cfg));
$r = $anon->get('cron.php?key=' . $cronKey);
check($r['status'] === 200 && str_contains($r['body'], 'No backup due yet'), 'cron with key but nothing due does nothing');
$db->prepare("UPDATE system_status SET updated_at = ? WHERE name = 'backup'")->execute([time() - 25 * 3600]);
$r = $anon->get('cron.php?key=' . $cronKey);
check($r['status'] === 200 && str_contains($r['body'], 'Backup created') && str_contains($r['body'], 'all match'), 'cron makes a backup and tests it when due', $r['body']);
$r = $anon->request('GET', 'cron.php', [], false, ['X-Cron-Key: ' . $cronKey]);
check(str_contains($r['body'], 'No backup due yet'), 'cron key can also be sent as a header');
for ($i = 0; $i < 4; $i++) {
    sleep(1); // backup names include the time
    $owner->get('index.php?page=backup');
    $owner->post('index.php?page=backup', ['action' => 'backup_create']);
}
check(count(list_backups($cfg)) === 3, 'only the newest 3 backups are kept (backup_keep = 3)', (string)count(list_backups($cfg)));
$out = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/cron.php') . ' --force 2>&1', $out, $code);
check($code === 0 && str_contains(implode("\n", $out), 'Backup created'), 'cron.php works from the command line (server cron)', implode(' ', $out));
// pseudo-cron: a normal page view triggers the backup when due
$db->prepare("UPDATE system_status SET updated_at = ? WHERE name = 'backup'")->execute([time() - 25 * 3600]);
$newestBefore = list_backups($cfg)[0]['name'];
sleep(1);
$owner->get('index.php?page=customers');
check(list_backups($cfg)[0]['name'] !== $newestBefore, 'without any cron job, a normal page view makes the overdue backup');

section('Encrypted backups (optional backup_password)');
$encCfg = $cfg;
$encCfg['backup_password'] = 'Test-Backup-Password-123';
$encCfg['storage_path'] = $tmp . '/enc-storage';
mkdir($encCfg['storage_path'] . '/proofs', 0777, true);
$encName = create_backup($db, $encCfg);
$z = new ZipArchive();
$z->open($encCfg['storage_path'] . '/backups/' . $encName);
check(@$z->getFromName('database.sql') === false, 'encrypted backup cannot be read without the password');
$z->close();
$encCfg['backup_password'] = 'wrong';
try {
    open_backup($encCfg['storage_path'] . '/backups/' . $encName, $encCfg);
    check(false, 'wrong password is refused');
} catch (RuntimeException $e) {
    check(true, 'wrong password is refused');
}
$encCfg['backup_password'] = 'Test-Backup-Password-123';
$verify = $db === null ? null : (db_driver($db) === 'sqlite'
    ? db_connect(['db_driver' => 'sqlite', 'db_path' => $tmp . '/enc-restore.sqlite'])
    : db_connect(array_merge($cfg, $cfg['restore_test'])));
$rep = restore_backup($encCfg['storage_path'] . '/backups/' . $encName, $verify, $encCfg);
check($rep['ok'], 'encrypted backup restores and verifies with the right password', implode(' ', $rep['problems']));

section('Disaster recovery: full restore from the command line');
$snapshotName = list_backups($cfg)[0]['name'];
$customersBefore = (int)one('SELECT COUNT(*) FROM customers');
$proofFile = (string)one('SELECT proof_file FROM payments WHERE proof_file IS NOT NULL ORDER BY payment_id LIMIT 1');
$db->exec('DELETE FROM documents');
$db->exec(db_driver($db) === 'sqlite' ? 'PRAGMA foreign_keys = OFF' : 'SET FOREIGN_KEY_CHECKS = 0');
$db->exec('DELETE FROM jobs');
$db->exec("UPDATE customers SET customer_name = 'Corrupted'");
unlink($proofDir . '/' . $proofFile);
$out = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/bin/restore.php') . ' --file=' . escapeshellarg($snapshotName) . ' 2>&1', $out, $code);
check($code === 1 && str_contains(implode(' ', $out), '--yes'), 'restore refuses to run without --yes');
$out = [];
$cmd = 'MOROKA_CONFIG=' . escapeshellarg($configFile) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/bin/restore.php')
    . ' --file=' . escapeshellarg($snapshotName) . ' --yes 2>&1';
exec($cmd, $out, $code);
check($code === 0 && str_contains(implode(' ', $out), 'All tables match'), 'full restore succeeded', implode(' | ', $out));
$db = db_connect($cfg);
check((int)one('SELECT COUNT(*) FROM customers') === $customersBefore && (int)one("SELECT COUNT(*) FROM customers WHERE customer_name = 'Corrupted'") === 0,
    'customer data is back');
check((int)one('SELECT COUNT(*) FROM jobs') === 2, 'deleted jobs are back');
check(is_file($proofDir . '/' . $proofFile), 'deleted proof-of-payment file is back');
$owner = new Client($base);
$owner->get('index.php?page=login');
$r = $owner->post('index.php?page=login', ['email' => 'owner@example.test', 'password' => 'Changed#20266']);
check(str_contains($r['body'], 'Good '), 'app works normally after the restore');
$owner->get('index.php?page=job_new');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c1, 'description' => 'After restore job',
    'status' => 'Pending', 'source_channel' => 'Other']);
check(str_contains($r['body'], "JOB-{$year}-0003 created"), 'reference numbers continue correctly after a restore', snippet($r['body']));

section('Server log');
$errors = is_file($tmp . '/php-errors.log') ? trim((string)file_get_contents($tmp . '/php-errors.log')) : '';
// The deliberate 9 MB upload above makes PHP log one "exceeds the limit" warning: that one is expected.
$errors = implode("\n", array_filter(explode("\n", $errors), fn($l) => trim($l) !== '' && !str_contains($l, 'POST Content-Length of')));
check($errors === '', 'no PHP warnings, notices or errors were logged during the whole run', substr($errors, 0, 2000));

// ============================================================================ summary
echo "\n" . str_repeat('=', 60) . "\n";
echo "Passed: {$PASS}   Failed: " . count($FAIL) . "\n";
foreach ($FAIL as $f) {
    echo " ✗ {$f}\n";
}
exit($FAIL ? 1 : 0);
