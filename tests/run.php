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
require APP_ROOT . '/includes/portal.php';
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
        '-d', 'error_log=' . $tmp . '/php-errors.log', '-S', "127.0.0.1:{$port}", '-t', APP_ROOT, __DIR__ . '/router.php'],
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
check(count($mysqlCols) === 19, 'schema.sql defines 19 tables', (string)count($mysqlCols));
check($mysqlCols === $sqliteCols, 'every table and column is identical in both schemas',
    json_encode(array_diff_key($mysqlCols, $sqliteCols)) . json_encode(array_diff_key($sqliteCols, $mysqlCols)));
check(!str_contains((string)file_get_contents(APP_ROOT . '/schema.sql'), '9340709333')
    && !str_contains((string)file_get_contents(APP_ROOT . '/schema.sql'), '078 944 5009'), 'no real bank account or phone number in schema.sql');

section('Front-end script safety');
$js = (string)file_get_contents(APP_ROOT . '/assets/app.js');
check(!preg_match('/\bform\.action\b/', $js), 'chat script never uses form.action (a field named "action" would hide the real URL)');
check(str_contains($js, "getAttribute('action')"), 'chat script reads the form address with getAttribute');
check((new Client($base))->get('this-page-does-not-exist')['status'] === 404, 'test server returns 404 for unknown URLs, like Apache');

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

section('Setup and first login');
$r = $owner->get('index.php');
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=login'), 'signed-out visitors are sent to log in');
$r = $owner->get('index.php?page=login');
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=setup'), 'with no accounts, login goes to setup');
$r = $owner->get('index.php?page=setup');
check($r['status'] === 200 && str_contains($r['body'], 'Create the owner account'), 'setup page shows');
$h = (new Client($base))->get('index.php?page=setup')['headers']; // fresh visitor, so a new session cookie is set
check(str_contains($h['content-security-policy'][0] ?? '', "script-src 'self'"), 'Content-Security-Policy header sent');
check(($h['x-frame-options'][0] ?? '') === 'DENY', 'X-Frame-Options: DENY (no clickjacking)');
check(($h['x-content-type-options'][0] ?? '') === 'nosniff', 'X-Content-Type-Options: nosniff');
$setCookie = implode(' | ', $h['set-cookie'] ?? []);
check(stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Lax') !== false, 'session cookie is HttpOnly and SameSite', $setCookie);
check(!preg_match('/<script(?![^>]*src=)/i', $r['body']), 'no inline scripts on pages');

$r = $owner->post('index.php?page=setup', ['csrf' => null, 'full_name' => 'Thabo Test', 'email_local' => 'owner',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 419, 'setup without CSRF token is rejected (419)');
$r = $owner->post('index.php?page=setup', ['csrf' => str_repeat('a', 64), 'full_name' => 'Thabo Test', 'email_local' => 'owner',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 419, 'setup with a wrong CSRF token is rejected (419)');
$owner->get('index.php?page=setup');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email_local' => 'owner', 'password' => 'short', 'password_confirm' => 'short']);
check(str_contains($r['body'], 'at least 10 characters'), 'weak password rejected');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email_local' => 'owner',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2027']);
check(str_contains($r['body'], 'do not match'), 'mismatched confirmation rejected');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email_local' => 'not an email!',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check(str_contains($r['body'], 'The email name may only use'), 'invalid email rejected');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email_local' => 'owner@gmail.com',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check(str_contains($r['body'], 'must end with @moroka.co.za'), 'owner email must use the business domain');
check(str_contains($r['body'], 'value="Thabo Test"'), 'form keeps what was typed after an error');
$sidBefore = $owner->cookie('moroka_sid');
$r = $owner->post('index.php?page=setup', ['full_name' => 'Thabo Test', 'email_local' => 'Owner',
    'password' => 'OwnerPass#2026', 'password_confirm' => 'OwnerPass#2026']);
check($r['status'] === 200 && str_contains($r['body'], 'Good '), 'owner account created and logged in', snippet($r['body']));
check($owner->cookie('moroka_sid') !== $sidBefore, 'session ID changes on login (no session fixation)');
preg_match('/<code class="secret">([A-Z0-9-]+)<\/code>/', $r['body'], $m);
$recoveryCode = $m[1] ?? '';
check(preg_match('/^[A-Z0-9]{5}(-[A-Z0-9]{5}){3}$/', $recoveryCode) === 1, 'recovery code shown once after setup', $recoveryCode);
check(one('SELECT email FROM users WHERE user_id = 1') === 'owner@moroka.co.za', 'email stored in lower case with the business domain');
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
check(preg_match('/data-invoice="INV-' . $year . '-0002"><span class="badge bad">.*?Overdue</s', $r['body']) === 1, 'invoice list shows Overdue');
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
check(str_contains($r['body'], "INV-{$year}-0003") && str_contains($r['body'], 'Due upon receipt'), 'converted to INV-YYYY-0003, due upon receipt', snippet($r['body']));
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
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email_local' => 'OWNER',
    'password' => 'StaffPass#2026', 'role' => 'admin']);
check(str_contains($r['body'], 'already used by another account'), 'duplicate email rejected (any letter case)');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email_local' => 'ayanda@gmail.com',
    'password' => 'StaffPass#2026', 'role' => 'admin']);
check(str_contains($r['body'], 'must end with @moroka.co.za'), 'staff accounts must use @moroka.co.za');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email_local' => 'ayanda.staff',
    'password' => 'StaffPass#2026', 'role' => 'superadmin']);
check(str_contains($r['body'], 'Choose a valid role'), 'invalid role rejected');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Ayanda Staff', 'email_local' => 'ayanda.staff',
    'password' => 'StaffPass#2026', 'role' => 'admin']);
check(str_contains($r['body'], 'Ayanda Staff can now log in as ayanda.staff@moroka.co.za'), 'office admin account created with business email', snippet($r['body']));
$staffId = (int)one("SELECT user_id FROM users WHERE email = 'ayanda.staff@moroka.co.za'");

$staff = new Client($base);
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Good '), 'staff can log in');
check(!str_contains($r['body'], 'page=settings') && !str_contains($r['body'], 'page=users'), 'staff menu has no owner pages');
foreach (['settings', 'users', 'backup'] as $p) {
    $r = $staff->get("index.php?page={$p}");
    check($r['status'] === 403, "staff blocked from {$p} page (403)");
}
$r = $staff->get('index.php?page=backup_download&file=x.zip');
check($r['status'] === 403, 'staff blocked from downloading backups');
$r = $staff->post('index.php', ['action' => 'settings_save', 'quotation_prefix' => 'HACK', 'invoice_prefix' => 'HAX', 'business_name' => 'Hacked']);
check($r['status'] === 403 && one('SELECT business_name FROM business_settings') === 'Moroka Plumbing', 'staff cannot change settings by posting directly');
$r = $staff->post('index.php', ['action' => 'user_save', 'full_name' => 'Sneaky', 'email_local' => 'sneaky', 'password' => 'Sneaky#20260', 'role' => 'owner']);
check($r['status'] === 403 && (int)one("SELECT COUNT(*) FROM users WHERE email = 'sneaky@moroka.co.za'") === 0, 'staff cannot create accounts');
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
check($r['status'] === 302 && str_contains((string)$r['location'], 'page=login'), 'deactivated staff is logged out on their very next click');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'deactivated staff cannot log in');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $staffId, 'active' => '1']);
check(str_contains($r['body'], 'can log in again'), 'owner reactivates staff');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Good '), 'reactivated staff can log in again');
// A second owner.
$owner->get('index.php?page=users');
$owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Second Owner', 'email_local' => 'owner2',
    'password' => 'Owner2Pass#2026', 'role' => 'owner']);
$owner2Id = (int)one("SELECT user_id FROM users WHERE email = 'owner2@moroka.co.za'");
$owner2 = new Client($base);
$owner2->get('index.php?page=login');
$r = $owner2->post('index.php?page=login', ['email' => 'owner2@moroka.co.za', 'password' => 'Owner2Pass#2026']);
check(str_contains($r['body'], 'page=users'), 'second owner logs in and sees owner pages');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $owner2Id, 'active' => '0']);
check(str_contains($r['body'], 'has been deactivated'), 'one owner can deactivate another owner');
check($owner2->get('index.php?page=users')['status'] === 302, 'deactivated owner is logged out immediately');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $owner2Id, 'active' => '0']);
check(str_contains($r['body'], 'at least one active owner') && (int)one('SELECT is_active FROM users WHERE user_id = 1') === 1,
    'last-active-owner rule holds');
// Role changes take effect on the next click.
$db->exec("UPDATE users SET role = 'owner' WHERE user_id = {$staffId}");
check($staff->get('index.php?page=users')['status'] === 200, 'promotion takes effect on the next click');
$db->exec("UPDATE users SET role = 'admin' WHERE user_id = {$staffId}");
check($staff->get('index.php?page=users')['status'] === 403, 'demotion takes effect on the next click');

section('Login rate limiting');
$bad = new Client($base);
$bad->get('index.php?page=login');
for ($i = 0; $i < 5; $i++) {
    $r = $bad->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'wrong-password-' . $i]);
}
check(str_contains($r['body'], 'Email or password is incorrect'), 'first 5 wrong passwords get the normal message');
$r = $bad->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Too many failed login attempts'), '6th attempt blocked for 15 minutes, even with the right password');
$r = $bad->post('index.php?page=login', ['email' => 'nobody@example.test', 'password' => 'whatever-123']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'unknown email gets the same message (no account discovery)');
check((int)one('SELECT COUNT(*) FROM login_attempts WHERE throttle_key LIKE ?', ['%@%']) === 0, 'attempt log stores hashes, not email addresses');
$db->exec('DELETE FROM login_attempts');
$bad->get('index.php?page=login');
$r = $bad->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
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
check($r['status'] === 302, "staff's existing session is logged out after the reset");
$r = $visitor->get('index.php?page=reset&token=' . $token);
check(str_contains($r['body'], 'invalid, has already been used'), 'reset link cannot be used twice');
$r = $visitor->post('index.php?page=reset&token=' . $token, ['password' => 'Hijack#123456', 'password_confirm' => 'Hijack#123456']);
check(str_contains($r['body'], 'invalid, has already been used'), 'reused link cannot set a password');
$staff->get('index.php?page=login');
$r = $staff->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'StaffPass#2026']);
check(str_contains($r['body'], 'Email or password is incorrect'), 'old password no longer works');
$r = $staff->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'NewStaffPass#1']);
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
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@moroka.co.za', 'recovery_code' => 'AAAAA-AAAAA-AAAAA-AAAAA',
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'do not match'), 'wrong recovery code refused');
$r = $lost->post('index.php?page=forgot', ['email' => 'ayanda.staff@moroka.co.za', 'recovery_code' => $recoveryCode,
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'do not match'), "owner's code does not work for another account");
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@moroka.co.za', 'recovery_code' => strtolower(str_replace('-', ' ', $recoveryCode)),
    'password' => 'Recovered#2026', 'password_confirm' => 'Recovered#2026']);
check(str_contains($r['body'], 'Your password has been changed'), 'correct recovery code resets the password (spacing/case tolerant)', snippet($r['body']));
preg_match('/<code class="secret">([A-Z0-9-]+)<\/code>/', $r['body'], $m);
$newCode = $m[1] ?? '';
check($newCode !== '' && $newCode !== $recoveryCode, 'a new recovery code is issued and shown once');
$r = $owner->get('index.php');
check($r['status'] === 302, "owner's old session is logged out after recovery");
$lost->get('index.php?page=forgot');
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@moroka.co.za', 'recovery_code' => $recoveryCode,
    'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
check(str_contains($r['body'], 'do not match'), 'old recovery code no longer works');
for ($i = 0; $i < 4; $i++) {
    $r = $lost->post('index.php?page=forgot', ['email' => 'owner@moroka.co.za', 'recovery_code' => 'WRONG-CODE' . $i,
        'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
}
$r = $lost->post('index.php?page=forgot', ['email' => 'owner@moroka.co.za', 'recovery_code' => $newCode,
    'password' => 'Another#20266', 'password_confirm' => 'Another#20266']);
check(str_contains($r['body'], 'Too many attempts'), 'recovery code guessing is rate limited');
$db->exec('DELETE FROM login_attempts');
$owner = new Client($base);
$owner->get('index.php?page=login');
$r = $owner->post('index.php?page=login', ['email' => 'owner@moroka.co.za', 'password' => 'Recovered#2026']);
check(str_contains($r['body'], 'Good '), 'owner logs in with the recovered password');

section('My account: change password and recovery code');
$owner->get('index.php?page=account');
$r = $owner->post('index.php?page=account', ['action' => 'account_password', 'current_password' => 'wrong',
    'password' => 'Changed#20266', 'password_confirm' => 'Changed#20266']);
check(str_contains($r['body'], 'current password is incorrect'), 'wrong current password refused');
$otherDevice = new Client($base);
$otherDevice->get('index.php?page=login');
$otherDevice->post('index.php?page=login', ['email' => 'owner@moroka.co.za', 'password' => 'Recovered#2026']);
$r = $owner->post('index.php?page=account', ['action' => 'account_password', 'current_password' => 'Recovered#2026',
    'password' => 'Changed#20266', 'password_confirm' => 'Changed#20266']);
check(str_contains($r['body'], 'Your password has been changed'), 'password changed');
check($owner->get('index.php')['status'] === 200, 'this device stays logged in');
check($otherDevice->get('index.php')['status'] === 302, 'other devices are logged out');
$owner->get('index.php?page=account');
$r = $owner->post('index.php?page=account', ['action' => 'recovery_regenerate', 'current_password' => 'Changed#20266']);
check(preg_match('/<code class="secret">[A-Z0-9-]{23}<\/code>/', $r['body']) === 1, 'owner can create a new recovery code');
$r = $staff->post('index.php?page=account', ['action' => 'recovery_regenerate', 'current_password' => 'NewStaffPass#1']);
check($r['status'] === 403, 'recovery codes are for owners only');


section('Plumber accounts');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Sipho Dlamini', 'email_local' => 'sipho.dlamini',
    'phone' => '071 000 0001', 'password' => 'Plumber1#2026', 'role' => 'plumber']);
check(str_contains($r['body'], 'sipho.dlamini@moroka.co.za'), 'plumber 1 created as sipho.dlamini@moroka.co.za', snippet($r['body']));
$owner->post('index.php?page=users', ['action' => 'user_save', 'full_name' => 'Thandi Nkosi', 'email_local' => 'thandi.nkosi',
    'phone' => '071 000 0002', 'password' => 'Plumber2#2026', 'role' => 'plumber']);
$pl1 = (int)one("SELECT user_id FROM users WHERE email = 'sipho.dlamini@moroka.co.za'");
$pl2 = (int)one("SELECT user_id FROM users WHERE email = 'thandi.nkosi@moroka.co.za'");
check($pl1 > 0 && $pl2 > 0 && one('SELECT role FROM users WHERE user_id = ?', [$pl2]) === 'plumber', 'two plumber accounts exist');
$plumber1 = new Client($base);
$plumber1->get('index.php?page=login');
$r = $plumber1->post('index.php?page=login', ['email' => 'sipho.dlamini@moroka.co.za', 'password' => 'Plumber1#2026']);
check(str_contains($r['body'], 'here is your work') && str_contains($r['body'], 'No open jobs right now'), 'plumber sees the field dashboard');
foreach (['customers', 'invoices', 'payments', 'quotations', 'documents', 'settings', 'users', 'request_new', 'billing'] as $p) {
    check($plumber1->get("index.php?page={$p}")['status'] === 403, "plumber blocked from {$p}");
}
check($plumber1->get('index.php?page=print&type=invoice&id=' . $i1)['status'] === 403, 'plumber cannot open invoices');
$plumber2 = new Client($base);
$plumber2->get('index.php?page=login');
$plumber2->post('index.php?page=login', ['email' => 'thandi.nkosi@moroka.co.za', 'password' => 'Plumber2#2026']);

section('Customer self-registration');
$cust = new Client($base);
$r = $cust->get('index.php?page=login');
check(str_contains($r['body'], 'Create a customer account'), 'login page links to customer registration');
$cust->get('index.php?page=register');
$reg = ['full_name' => 'Nomsa Customer', 'email' => 'nomsa@example.test', 'phone' => '082 555 0000', 'address' => '12 Pipe Street, Soweto',
    'password' => 'Customer#2026', 'password_confirm' => 'Customer#2026', 'consent' => '1'];
$r = $cust->post('index.php?page=register', ['consent' => ''] + $reg);
check(str_contains($r['body'], 'Please agree'), 'registration needs consent');
$r = $cust->post('index.php?page=register', ['email' => 'fake@moroka.co.za'] + $reg);
check(str_contains($r['body'], 'are for Moroka Plumbing staff'), 'customers cannot register with a staff email');
$r = $cust->post('index.php?page=register', ['phone' => ''] + $reg);
check(str_contains($r['body'], 'Phone number is required'), 'phone number required');
$r = $cust->post('index.php?page=register', ['email' => 'OWNER@moroka.co.za'] + $reg);
check(str_contains($r['body'], 'are for Moroka Plumbing staff'), 'existing staff email refused');
$r = $cust->post('index.php?page=register', $reg);
check(str_contains((string)($r['redirected_from']['location'] ?? ''), 'page=login') && str_contains($r['body'], 'Your account has been created, Nomsa')
    && str_contains($r['body'], 'Please log in'), 'after registering, the customer is sent to the login page', snippet($r['body']));
check(str_contains($r['body'], 'value="nomsa@example.test"'), 'login form is pre-filled with their email');
check(str_contains($r['body'], 'Log in to your new account') && !str_contains($r['body'], 'Create a customer account'),
    'after registering, the login page has no "create account" shortcut');
check($cust->get('index.php?page=billing')['status'] === 302, 'registering does not sign the customer in by itself');
$r = $cust->get('index.php?page=login');
check(!str_contains($r['body'], 'value="nomsa@example.test"'), 'email pre-fill is used only once');
$r = $cust->post('index.php?page=login', ['email' => 'nomsa@example.test', 'password' => 'wrong-password-1']);
check(str_contains($r['body'], 'incorrect') && !str_contains($r['body'], 'Create a customer account'), 'shortcut stays hidden after a mistyped password');
$db->exec('DELETE FROM login_attempts');
$r = $cust->post('index.php?page=login', ['email' => 'nomsa@example.test', 'password' => 'Customer#2026']);
check(str_contains($r['body'], 'Welcome, Nomsa') && str_contains($r['body'], 'Customer portal'), 'customer logs in and sees the portal', snippet($r['body']));
check(str_contains((new Client($base))->get('index.php?page=login')['body'], 'Create a customer account'), 'new visitors still see the "create account" option');
$nomsaCid = (int)one("SELECT customer_id FROM users WHERE email = 'nomsa@example.test' AND role = 'customer'");
check($nomsaCid > 0 && one('SELECT customer_name FROM customers WHERE customer_id = ?', [$nomsaCid]) === 'Nomsa Customer', 'customer record linked to the account');
$dup = new Client($base);
$dup->get('index.php?page=register');
$r = $dup->post('index.php?page=register', $reg);
check(str_contains($r['body'], 'already exists'), 'duplicate registration refused');
foreach (['customers', 'jobs', 'invoices', 'payments', 'quotations', 'users', 'settings', 'backup', 'job_new'] as $p) {
    check($cust->get("index.php?page={$p}")['status'] === 403, "customer blocked from {$p}");
}
$r = $cust->post('index.php', ['action' => 'customer_save', 'customer_name' => 'Hacker']);
check($r['status'] === 403, 'customer cannot use office actions');
$r = $cust->post('index.php', ['action' => 'submission_review', 'submission_id' => 1, 'decision' => 'approve']);
check($r['status'] === 403, 'customer cannot approve payments');
check($cust->get('index.php?page=print&type=invoice&id=' . $i1)['status'] === 404, "customer cannot open another customer's invoice");
check($cust->get('index.php?page=print&type=quotation&id=' . $q1)['status'] === 404, "customer cannot open another customer's quotation");
check($cust->get('index.php?page=proof&id=' . $pAttach)['status'] === 403, 'customer cannot open office payment proofs');

section('Service requests are assigned to plumbers automatically');
$cust->get('index.php?page=request_new');
$req = ['action' => 'request_create', 'service_type' => 'Burst geyser', 'urgency' => 'Emergency',
    'description' => 'Geyser burst in the roof, water coming through the ceiling.', 'job_address' => '12 Pipe Street, Soweto',
    'scheduled_date' => '', 'latitude' => '-26.2485', 'longitude' => '27.8540', 'accuracy' => '18'];
$r = $cust->post('index.php?page=request_new', ['service_type' => 'Spa install'] + $req);
check(str_contains($r['body'], 'Choose a valid service'), 'unknown service refused');
$r = $cust->post('index.php?page=request_new', ['scheduled_date' => $yesterday] + $req);
check(str_contains($r['body'], 'cannot be in the past'), 'past preferred date refused');
$r = $cust->post('index.php?page=request_new', ['latitude' => '200'] + $req);
check(str_contains($r['body'], 'location could not be read'), 'impossible coordinates refused');
$r = $cust->post('index.php?page=request_new', ['description' => 'abc'] + $req);
check(str_contains($r['body'], 'at least 5 characters') && str_contains($r['body'], 'value="Burst geyser" required checked'), 'short description refused, choices kept');
$jobsBeforeReq = (int)one('SELECT COUNT(*) FROM jobs');
$r = $cust->post('index.php?page=request_new', $req);
check(str_contains($r['body'], 'has been received') && str_contains($r['body'], 'Assigned to Sipho Dlamini'), 'request 1 created and assigned to plumber 1', snippet($r['body']));
check(str_contains($r['body'], 'Open in Google Maps') && str_contains($r['body'], 'maps/search/?api=1&amp;query=-26.248500%2C27.854000'), 'shared location shown with a maps link');
$rq1 = (int)one('SELECT MAX(job_id) FROM jobs');
check((int)one('SELECT COUNT(*) FROM jobs') === $jobsBeforeReq + 1 && one('SELECT source_channel FROM jobs WHERE job_id = ?', [$rq1]) === 'Customer portal'
    && (float)one('SELECT location_lat FROM jobs WHERE job_id = ?', [$rq1]) === -26.2485, 'job saved with source and location');
$cust->get('index.php?page=request_new');
$cust->post('index.php?page=request_new', ['service_type' => 'Blocked drain', 'urgency' => 'Normal', 'latitude' => '', 'longitude' => '', 'accuracy' => ''] + $req);
$rq2 = (int)one('SELECT MAX(job_id) FROM jobs');
check((int)one('SELECT assigned_to FROM jobs WHERE job_id = ?', [$rq2]) === $pl2, 'request 2 goes to plumber 2 (fewest open jobs)');
$cust->get('index.php?page=request_new');
$cust->post('index.php?page=request_new', ['service_type' => 'Leaking pipe', 'urgency' => 'Urgent', 'latitude' => '', 'longitude' => '', 'accuracy' => ''] + $req);
$rq3 = (int)one('SELECT MAX(job_id) FROM jobs');
check((int)one('SELECT assigned_to FROM jobs WHERE job_id = ?', [$rq3]) === $pl1, 'request 3 goes to plumber 1 (tie: longest since last job)');
$r = $cust->get('index.php?page=requests');
check(substr_count($r['body'], 'index.php?page=job_view&amp;id=') === 3, 'customer sees their 3 requests');

section('Plumbers see only their own jobs');
$r = $plumber1->get('index.php');
check(str_contains($r['body'], 'Burst geyser') && str_contains($r['body'], 'Leaking pipe') && !str_contains($r['body'], 'Blocked drain'), "plumber 1's dashboard lists only their jobs");
check(str_contains($r['body'], 'Emergency') && str_contains($r['body'], '082 555 0000'), 'plumber sees urgency and customer phone');
$r = $plumber1->get('index.php?page=jobs&status=');
check(!str_contains($r['body'], 'Blocked drain') && !str_contains($r['body'], 'Burst geyser pipe in roof'), 'jobs page hides other plumbers\' and unassigned jobs');
$r = $plumber1->get('index.php?page=job_view&id=' . $rq2);
check($r['status'] === 404 && str_contains($r['body'], 'Job not found'), "plumber 1 cannot open plumber 2's job");
$r = $plumber1->request('GET', 'index.php?page=messages&job=' . $rq2 . '&after=0', [], false, ['Accept: application/json', 'X-Requested-With: fetch']);
check($r['status'] === 404, "plumber 1 cannot read plumber 2's chat");
$plumber1->get('index.php?page=job_view&id=' . $rq1);
$r = $plumber1->post('index.php?page=job_view&id=' . $rq1, ['action' => 'job_status', 'job_id' => $rq1, 'status' => 'Cancelled', 'return' => 'job_view']);
check(str_contains($r['body'], 'Choose a valid job status'), 'plumbers cannot cancel jobs');
$r = $plumber1->post('index.php?page=job_view&id=' . $rq1, ['action' => 'job_status', 'job_id' => $rq2, 'status' => 'Completed', 'return' => 'job_view']);
check(str_contains($r['body'], 'Job not found') && one('SELECT status FROM jobs WHERE job_id = ?', [$rq2]) === 'Pending', "plumber cannot update someone else's job");
$r = $plumber1->post('index.php?page=job_view&id=' . $rq1, ['action' => 'job_status', 'job_id' => $rq1, 'status' => 'In Progress', 'return' => 'job_view']);
check(str_contains($r['body'], 'is now In Progress') && str_contains($r['body'], 'Status changed to In Progress by Sipho Dlamini'), 'plumber starts the job; chat shows it');

section('Job chat');
$json = ['Accept: application/json', 'X-Requested-With: fetch'];
$cust->get('index.php?page=job_view&id=' . $rq1);
$r = $cust->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'Hi, the gate code is 1234.', 'csrf' => $cust->csrf], false, $json);
$d = json_decode($r['body'], true);
check($r['status'] === 200 && ($d['ok'] ?? false) === true, 'customer sends a message (background request)', $r['body']);
$r = $cust->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => '   ', 'csrf' => $cust->csrf], false, $json);
check($r['status'] === 422 && str_contains($r['body'], 'Message is required'), 'empty message refused with a JSON error');
$r = $cust->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'x', 'csrf' => 'bad'], false, $json);
$d = json_decode($r['body'], true);
check($r['status'] === 419 && ($d['ok'] ?? true) === false && ($d['reload'] ?? false) === true && str_contains($d['error'] ?? '', 'another tab'),
    'a stale chat page gets a clear JSON explanation (not a blank error)', $r['body']);
$r = (new Client($base))->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=0', [], false, $json);
$d = json_decode($r['body'], true);
check($r['status'] === 401 && str_contains($d['error'] ?? '', 'logged out'), 'signed-out chat feed answers with JSON 401');
$r = $plumber1->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=0', [], false, $json);
$d = json_decode($r['body'], true);
$last = end($d['messages']);
check(($d['ok'] ?? false) && $last['body'] === 'Hi, the gate code is 1234.' && $last['sender'] === 'Nomsa Customer' && $last['mine'] === false, 'plumber receives the message in the live feed');
check(str_contains($r['headers']['content-type'][0] ?? '', 'application/json'), 'feed is JSON');
// Same browser, two accounts: the plumber's chat tab goes stale when a customer logs in in another tab.
$shared = new Client($base);
$shared->get('index.php?page=login');
$shared->post('index.php?page=login', ['email' => 'sipho.dlamini@moroka.co.za', 'password' => 'Plumber1#2026']);
$shared->get('index.php?page=job_view&id=' . $rq1);
$plumberToken = $shared->csrf;
$shared->post('index.php?page=logout', []);
$shared->get('index.php?page=login');
$shared->post('index.php?page=login', ['email' => 'nomsa@example.test', 'password' => 'Customer#2026']);
$r = $shared->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'from stale tab', 'csrf' => $plumberToken], false, $json);
$d = json_decode($r['body'], true);
check($r['status'] === 419 && ($d['reload'] ?? false) === true && (int)one("SELECT COUNT(*) FROM job_messages WHERE body = 'from stale tab'") === 0,
    'message from a stale tab is refused with an explanation, never posted as the wrong person');
$r = $shared->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=0', [], false, $json);
$d = json_decode($r['body'], true);
check(($d['user'] ?? 0) === (int)one("SELECT user_id FROM users WHERE email = 'nomsa@example.test'"), 'chat feed reports who is logged in, so the page can warn');
$xss = '<img src=x onerror=alert(1)> on my way';
$r = $plumber1->post('index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => $xss]);
check(str_contains($r['body'], '&lt;img src=x onerror=alert(1)&gt; on my way') && !str_contains($r['body'], '<img src=x'), 'plumber reply shown escaped (no XSS)');
$r = $cust->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=' . (int)$last['id'], [], false, $json);
$u = json_decode($cust->request('GET', 'index.php?page=unread', [], false, $json)['body'], true);
check(($u['total'] ?? -1) === 1, 'a chat open in a background tab does NOT mark messages read', json_encode($u));
$r = $cust->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=' . (int)$last['id'] . '&seen=1', [], false, $json);
check(str_contains($r['body'], 'u003Cimg src=x') && !str_contains($r['body'], '<img'), 'JSON feed escapes HTML too', substr($r['body'], 0, 300));
$r = $cust->get('index.php');
check(str_contains($r['body'], 'data-unread-badge hidden>') && preg_match('/data-unread-total>0</', $r['body']) === 1, 'messages seen in the open chat are not counted as unread');
$plumber1->post('index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'Arriving in 20 minutes.']);
$r = $cust->get('index.php');
check(preg_match('/My requests<\/span><em class="nav-count" data-unread-badge>1</', $r['body']) === 1 && preg_match('/data-unread-total>1</', $r['body']) === 1,
    'customer sees 1 unread message in the menu and on Home');
$u = json_decode($cust->request('GET', 'index.php?page=unread', [], false, $json)['body'], true);
check(($u['ok'] ?? false) && $u['total'] === 1, 'live unread feed reports 1 (Home updates without reloading)');
$u = json_decode($plumber1->request('GET', 'index.php?page=unread', [], false, $json)['body'], true);
check(($u['ok'] ?? false) && $u['total'] >= 1, "plumber sees the customer's unread messages too", json_encode($u));
$plumber1->get('index.php?page=job_view&id=' . $rq1);
$plumber1->get('index.php?page=job_view&id=' . $rq3);
$u = json_decode($plumber1->request('GET', 'index.php?page=unread', [], false, $json)['body'], true);
check(($u['total'] ?? -1) === 0, "after opening the chat the plumber has none unread (their own messages never count)", json_encode($u));
// Unread counts belong to the right job: a message in job A must never show as unread on job B.
$_SESSION['user'] = ['user_id' => $pl2, 'role' => 'plumber', 'customer_id' => 0];
$counts = unread_counts($db, [$rq1, $rq2, $rq3]);
$expected = [];
foreach ([$rq1, $rq2, $rq3] as $jid) {
    $n = (int)one('SELECT COUNT(*) FROM job_messages m LEFT JOIN job_message_reads r ON r.job_id = m.job_id AND r.user_id = ?
        WHERE m.job_id = ? AND (m.sender_id IS NULL OR m.sender_id <> ?) AND m.message_id > COALESCE(r.last_read_id, 0)', [$pl2, $jid, $pl2]);
    if ($n) { $expected[$jid] = $n; }
}
ksort($counts);
check($counts === $expected, 'unread counts are attributed to the correct job', json_encode($counts) . ' vs ' . json_encode($expected));
$_SESSION = [];
$cust->get('index.php?page=job_view&id=' . $rq1);
$r = $cust->get('index.php');
check(str_contains($r['body'], 'data-unread-badge hidden>'), 'unread count clears after opening the chat');
$cust->get('index.php?page=job_view&id=' . $rq1);
$r = $cust->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => '',
    'latitude' => '-26.2500', 'longitude' => '27.8600', 'accuracy' => '9', 'csrf' => $cust->csrf], false, $json);
check(str_contains($r['body'], '"ok":true') && one("SELECT kind FROM job_messages WHERE job_id = ? ORDER BY message_id DESC LIMIT 1", [$rq1]) === 'location'
    && (float)one('SELECT location_lng FROM jobs WHERE job_id = ?', [$rq1]) === 27.86, 'customer shares live location from the chat');
$r = $plumber2->post('index.php?page=job_view&id=' . $rq2, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'snooping']);
check(str_contains($r['body'], 'Job not found') && (int)one("SELECT COUNT(*) FROM job_messages WHERE body = 'snooping'") === 0, "plumber cannot post in another plumber's job");
$other = new Client($base);
$other->get('index.php?page=register');
$other->post('index.php?page=register', ['email' => 'other@example.test', 'full_name' => 'Other Customer'] + $reg);
$other->post('index.php?page=login', ['email' => 'other@example.test', 'password' => 'Customer#2026']);
$r = $other->get('index.php?page=job_view&id=' . $rq1);
check($r['status'] === 404, "another customer cannot open Nomsa's job");
$r = $other->request('GET', 'index.php?page=messages&job=' . $rq1 . '&after=0', [], false, $json);
check($r['status'] === 404 && !str_contains($r['body'], 'gate code'), "another customer cannot read Nomsa's chat");
$sent = 0;
for ($i = 0; $i < 22; $i++) {
    $r = $cust->request('POST', 'index.php?page=job_view&id=' . $rq1, ['action' => 'message_send', 'job_id' => $rq1, 'body' => 'spam ' . $i, 'csrf' => $cust->csrf], false, $json);
    if ($r['status'] === 200) {
        $sent++;
    }
}
check($sent < 22 && str_contains($r['body'], 'very quickly'), 'chat flooding is rate limited', "sent {$sent}");
$db->exec('DELETE FROM login_attempts');
$r = $owner->get('index.php?page=job_view&id=' . $rq1);
check(str_contains($r['body'], 'gate code') && str_contains($r['body'], 'Update assignment'), 'office sees the chat and can reassign');

section('Reassigning work');
$owner->post('index.php?page=job_view&id=' . $rq2, ['action' => 'job_save', 'job_id' => $rq2, 'customer_id' => $nomsaCid,
    'description' => 'Blocked drain', 'job_address' => '12 Pipe Street', 'status' => 'Pending', 'source_channel' => 'Customer portal',
    'service_type' => 'Blocked drain', 'urgency' => 'Normal', 'assign' => (string)$pl1]);
check((int)one('SELECT assigned_to FROM jobs WHERE job_id = ?', [$rq2]) === $pl1, 'office assigns a job to a chosen plumber');
$r = $owner->post('index.php?page=job_view&id=' . $rq2, ['action' => 'job_save', 'job_id' => $rq2, 'customer_id' => $nomsaCid,
    'description' => 'Blocked drain', 'status' => 'Pending', 'source_channel' => 'Customer portal', 'assign' => (string)$staffId]);
check(str_contains($r['body'], 'Choose an active plumber') && (int)one('SELECT assigned_to FROM jobs WHERE job_id = ?', [$rq2]) === $pl1, 'cannot assign a job to a non-plumber');
$owner->get('index.php?page=users');
$r = $owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $pl1, 'active' => '0']);
check(str_contains($r['body'], 'open job(s) were reassigned'), 'deactivating a plumber reassigns their open jobs', snippet($r['body']));
check((int)one("SELECT COUNT(*) FROM jobs WHERE assigned_to = ? AND status IN ('Pending', 'In Progress')", [$pl1]) === 0
    && (int)one('SELECT assigned_to FROM jobs WHERE job_id = ?', [$rq1]) === $pl2, 'all of them now belong to plumber 2');
check($plumber1->get('index.php')['status'] === 302, 'deactivated plumber is logged out');
$owner->post('index.php?page=users', ['action' => 'user_toggle', 'user_id' => $pl1, 'active' => '1']);

section('Customer proof of payment and verification');
$owner->get('index.php?page=invoice_new');
$r = $owner->post('index.php?page=invoice_new', ['action' => 'document_create', 'doc_type' => 'invoice', 'customer_id' => $nomsaCid, 'job_id' => $rq1,
    'issue_date' => $today, 'due_date' => '', 'item_description' => ['Replace geyser element'], 'item_qty' => ['1'], 'item_price' => ['1500'], 'notes' => '']);
$ni = (int)one('SELECT MAX(invoice_id) FROM invoices');
check((int)one('SELECT customer_id FROM invoices WHERE invoice_id = ?', [$ni]) === $nomsaCid, 'office invoices the customer');
$niNum = (string)one('SELECT invoice_number FROM invoices WHERE invoice_id = ?', [$ni]);
$r = $cust->get('index.php?page=billing');
check(str_contains($r['body'], $niNum) && str_contains($r['body'], 'Send proof') && !str_contains($r['body'], "INV-{$year}-0001<"), 'customer sees only their own invoice');
check($cust->get('index.php?page=print&type=invoice&id=' . $ni)['status'] === 200, 'customer can open their own invoice');
check($other->get('index.php?page=pay&invoice=' . $ni)['status'] === 404, "another customer cannot open Nomsa's payment page");
$r = $cust->get('index.php?page=pay&invoice=' . $ni);
check(str_contains($r['body'], 'Pay by EFT') && str_contains($r['body'], 'data-copy="' . $niNum . '"'), 'payment page shows banking details with copy buttons');
$sub = ['action' => 'submission_create', 'invoice_id' => $ni, 'amount' => '1000.00', 'payment_date' => $today, 'payment_method' => 'EFT', 'reference' => $niNum, 'notes' => ''];
$r = $cust->post('index.php?page=pay&invoice=' . $ni, $sub);
check(str_contains($r['body'], 'Attach your proof of payment'), 'proof file is required');
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $cust->post('index.php?page=pay&invoice=' . $ni, ['amount' => '1500.01'] + $sub, true, ['proof' => upload($tmp, 'slip.png', $PNG, 'image/png')]);
check(str_contains($r['body'], 'cannot be more than the balance'), 'amount above the balance refused');
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $cust->post('index.php?page=pay&invoice=' . $ni, $sub, true, ['proof' => upload($tmp, 'evil.png', '<?php echo 1;', 'image/png')]);
check(str_contains($r['body'], 'must be a PDF, JPG or PNG'), 'fake image refused for customers too');
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $other->post('index.php?page=pay&invoice=' . $ni, ['csrf' => $other->csrf] + $sub, true, ['proof' => upload($tmp, 'slip.png', $PNG, 'image/png')]);
check(str_contains($r['body'], 'Invoice not found') && (int)one('SELECT COUNT(*) FROM payment_submissions') === 0, "another customer cannot send proof for Nomsa's invoice");
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $cust->post('index.php?page=pay&invoice=' . $ni, $sub, true, ['proof' => upload($tmp, 'slip.png', $PNG, 'image/png')]);
check(str_contains($r['body'], 'was sent') && preg_match('/data-invoice="' . $niNum . '"><span class="badge info">.*?Awaiting verification/s', $r['body']) === 1,
    'proof sent; invoice now shows "Awaiting verification"', snippet($r['body']));
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$ni]) === 'Issued' && (int)one('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$ni]) === 0,
    'nothing is marked paid until the office verifies it');
$s1 = (int)one('SELECT MAX(submission_id) FROM payment_submissions');
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $cust->post('index.php?page=pay&invoice=' . $ni, $sub, true, ['proof' => upload($tmp, 'slip2.png', $PNG, 'image/png')]);
check(str_contains($r['body'], 'already sent proof'), 'only one proof at a time per invoice');
check($cust->get('index.php?page=submission_proof&id=' . $s1)['body'] === $PNG, 'customer can view the file they sent');
check($other->get('index.php?page=submission_proof&id=' . $s1)['status'] === 404, "other customers cannot view it");
check($plumber2->get('index.php?page=submission_proof&id=' . $s1)['status'] === 403, 'plumbers cannot view it');
$r = $owner->get('index.php');
check(str_contains($r['body'], '1 proof(s) of payment'), 'office dashboard flags the proof');
$r = $owner->get('index.php?page=payments');
check(str_contains($r['body'], 'Customer says they paid <b>R 1,000.00</b>') && str_contains($r['body'], 'submission_proof&amp;id=' . $s1), 'proof appears in the verification queue');
check($owner->get('index.php?page=submission_proof&id=' . $s1)['body'] === $PNG, 'office can view the proof');
$r = $owner->post('index.php?page=payments', ['action' => 'submission_review', 'submission_id' => $s1, 'decision' => 'reject', 'review_note' => '']);
check(str_contains($r['body'], 'Reason for rejecting is required'), 'rejecting needs a reason');
$r = $owner->post('index.php?page=payments', ['action' => 'submission_review', 'submission_id' => $s1, 'decision' => 'reject', 'review_note' => 'Not in our account yet']);
check(str_contains($r['body'], 'rejected'), 'office rejects the proof');
$r = $cust->get('index.php?page=billing');
check(str_contains($r['body'], 'Not in our account yet') && preg_match('/data-invoice="' . $niNum . '"><span class="badge neutral">Issued/s', $r['body']) === 1, 'customer sees the reason; invoice back to Issued');
$cust->get('index.php?page=pay&invoice=' . $ni);
$r = $cust->post('index.php?page=pay&invoice=' . $ni, ['amount' => '1500.00'] + $sub, true, ['proof' => upload($tmp, 'statement.pdf', $PDF, 'application/pdf')]);
$s2 = (int)one('SELECT MAX(submission_id) FROM payment_submissions');
check($s2 > $s1 && str_contains($r['body'], 'was sent'), 'customer sends a new proof');
$owner->get('index.php?page=payments');
$r = $owner->post('index.php?page=payments', ['action' => 'submission_review', 'submission_id' => $s2, 'decision' => 'approve', 'amount' => '1600']);
check(str_contains($r['body'], 'more than the outstanding balance'), 'cannot approve more than the balance');
$r = $owner->post('index.php?page=payments', ['action' => 'submission_review', 'submission_id' => $s2, 'decision' => 'approve', 'amount' => '1500.00']);
check(str_contains($r['body'], 'verified and recorded'), 'office approves the proof', snippet($r['body']));
check(one('SELECT status FROM invoices WHERE invoice_id = ?', [$ni]) === 'Paid' && one('SELECT status FROM payment_submissions WHERE submission_id = ?', [$s2]) === 'Approved', 'invoice is now Paid');
$payFile = (string)one('SELECT proof_file FROM payments WHERE invoice_id = ?', [$ni]);
check($payFile !== (string)one('SELECT proof_file FROM payment_submissions WHERE submission_id = ?', [$s2]) && is_file($proofDir . '/' . $payFile), 'payment keeps its own copy of the proof file');
$r = $owner->post('index.php?page=payments', ['action' => 'submission_review', 'submission_id' => $s2, 'decision' => 'approve', 'amount' => '1']);
check(str_contains($r['body'], 'already been reviewed') && (int)one('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$ni]) === 1, 'a proof cannot be approved twice');
$r = $cust->get('index.php?page=billing');
check(preg_match('/data-invoice="' . $niNum . '"><span class="badge good">.*?Paid/s', $r['body']) === 1 && !str_contains($r['body'], 'Send proof'), "customer's invoice shows Paid");

section('Inviting existing customers to the portal');
$owner->get('index.php?page=customer_edit&id=' . $c2);
$r = $owner->post('index.php?page=customer_edit&id=' . $c2, ['action' => 'portal_invite', 'customer_id' => $c2]);
check(str_contains($r['body'], 'Add a valid email address'), 'customer without email cannot be invited');
$r = $owner->post('index.php?page=customer_edit&id=' . $c1, ['action' => 'portal_invite', 'customer_id' => $c1]);
preg_match('#token=([a-f0-9]{64})#', $r['body'], $m);
check(isset($m[1]) && str_contains($r['body'], 'expires in 7 days'), 'office creates a 7-day login link');
$siphoC = new Client($base);
$siphoC->get('index.php?page=reset&token=' . $m[1]);
$r = $siphoC->post('index.php?page=reset&token=' . $m[1], ['password' => 'SiphoCust#2026', 'password_confirm' => 'SiphoCust#2026']);
check(str_contains($r['body'], 'Your new password is set'), 'customer sets a password with the link');
$siphoC->get('index.php?page=login');
$r = $siphoC->post('index.php?page=login', ['email' => 'sipho@example.test', 'password' => 'SiphoCust#2026']);
check(str_contains($r['body'], 'Customer portal'), 'invited customer logs in');
$r = $siphoC->get('index.php?page=billing');
check(str_contains($r['body'], "INV-{$year}-0001") && !str_contains($r['body'], $niNum), "invited customer sees their existing invoices, not Nomsa's");
$owner->post('index.php?page=customer_edit&id=' . $c1, ['action' => 'portal_toggle', 'customer_id' => $c1, 'active' => '0']);
check($siphoC->get('index.php')['status'] === 302, 'switching off portal access signs the customer out');

section('Customer profile');
$cust->get('index.php?page=account');
$r = $cust->post('index.php?page=account', ['action' => 'profile_save', 'full_name' => 'Nomsa M Customer', 'phone' => '082 555 1111', 'address' => '14 Pipe Street, Soweto']);
check(str_contains($r['body'], 'Your details have been saved') && one('SELECT phone FROM customers WHERE customer_id = ?', [$nomsaCid]) === '082 555 1111', 'customer updates their details');
$r = $cust->post('index.php?page=account', ['action' => 'profile_save', 'full_name' => 'N', 'phone' => '082 555 1111', 'address' => '14 Pipe Street']);
check(str_contains($r['body'], 'at least 2 characters'), 'profile is validated');


section('Customer quotation requests go to the office, not plumbers');
$jobsBeforeQ = (int)one('SELECT COUNT(*) FROM jobs');
$r = $cust->get('index.php?page=quote_request');
check($r['status'] === 200 && str_contains($r['body'], 'Request a quotation'), 'customer can open the quotation request page');
$plumberQ = new Client($base);
$plumberQ->get('index.php?page=login');
$plumberQ->post('index.php?page=login', ['email' => 'thandi.nkosi@moroka.co.za', 'password' => 'Plumber2#2026']);
check($plumberQ->get('index.php?page=quote_requests')['status'] === 403 && $plumberQ->get('index.php?page=quote_request')['status'] === 403, 'plumbers cannot see quotation requests');
check($cust->get('index.php?page=quote_requests')['status'] === 403, 'customers cannot open the office queue');
$qr = ['action' => 'quote_request_create', 'service_type' => 'Bathroom renovation', 'description' => 'Retile bathroom floor (6 m2) and replace shower mixer.',
    'job_address' => '14 Pipe Street, Soweto', 'preferred_date' => ''];
$r = $cust->post('index.php?page=quote_request', ['service_type' => 'Pool'] + $qr);
check(str_contains($r['body'], 'Choose a valid service'), 'unknown service refused');
$r = $cust->post('index.php?page=quote_request', ['preferred_date' => $yesterday] + $qr);
check(str_contains($r['body'], 'cannot be in the past'), 'past preferred date refused');
$r = $cust->post('index.php?page=quote_request', ['description' => 'abc'] + $qr);
check(str_contains($r['body'], 'at least 5 characters') && str_contains($r['body'], 'value="Bathroom renovation" required checked'), 'short description refused, choices kept');
$r = $cust->post('index.php?page=quote_request', $qr);
check(str_contains($r['body'], 'sent to our office') && str_contains($r['body'], 'With our office'), 'customer sends a quotation request', snippet($r['body']));
$qr1 = (int)one('SELECT MAX(request_id) FROM quote_requests');
check(one('SELECT status FROM quote_requests WHERE request_id = ?', [$qr1]) === 'New' && (int)one('SELECT COUNT(*) FROM jobs') === $jobsBeforeQ,
    'request is waiting for the office; no job or plumber assignment was created');
$r = $owner->get('index.php');
check(str_contains($r['body'], '1 quotation request(s)') && preg_match('/Quotation requests<\/span><em class="nav-count">1</', $r['body']) === 1, 'office is alerted automatically (dashboard + menu badge)');
$adminQ = new Client($base);
$adminQ->get('index.php?page=login');
$adminQ->post('index.php?page=login', ['email' => 'ayanda.staff@moroka.co.za', 'password' => 'NewStaffPass#1']);
$r = $adminQ->get('index.php?page=quote_requests');
check($r['status'] === 200 && str_contains($r['body'], 'Retile bathroom floor'), 'office administrators see the request');
$r = $owner->get('index.php?page=quote_new&request=' . $qr1);
check(str_contains($r['body'], 'Answering <b>Nomsa M Customer</b>') && preg_match('/value="' . $nomsaCid . '" selected/', $r['body']) === 1
    && str_contains($r['body'], 'name="quote_request_id" value="' . $qr1 . '"'), 'quotation form is pre-filled from the request');
$qdoc = ['action' => 'document_create', 'doc_type' => 'quotation', 'customer_id' => $nomsaCid, 'job_id' => '', 'issue_date' => $today, 'valid_until' => '',
    'item_description' => ['Bathroom floor tiling (6 m2)', 'Replace shower mixer'], 'item_qty' => ['6', '1'], 'item_price' => ['350', '900'], 'notes' => '', 'quote_request_id' => $qr1];
$r = $owner->post('index.php?page=quote_new&request=' . $qr1, ['customer_id' => $c1] + $qdoc);
check(str_contains($r['body'], 'belongs to another customer') && one('SELECT status FROM quote_requests WHERE request_id = ?', [$qr1]) === 'New',
    "a request can't be answered with another customer's quotation");
$r = $owner->post('index.php?page=quote_new&request=' . $qr1, $qdoc);
$qq = (int)one('SELECT quotation_id FROM quote_requests WHERE request_id = ?', [$qr1]);
check(str_contains($r['body'], 'R 3,000.00') && one('SELECT status FROM quote_requests WHERE request_id = ?', [$qr1]) === 'Quoted' && $qq > 0,
    'office creates the quotation; request marked Quoted and linked', snippet($r['body']));
$owner->get('index.php?page=quote_new&request=' . $qr1);
$r = $owner->post('index.php?page=quote_new&request=' . $qr1, $qdoc);
check(str_contains($r['body'], 'already been answered') && (int)one('SELECT COUNT(*) FROM quotations WHERE customer_id = ?', [$nomsaCid]) === 1, 'a request is answered only once');
$r = $cust->get('index.php?page=quote_request');
check(str_contains($r['body'], 'Quotation ready') && str_contains($r['body'], 'type=quotation&amp;id=' . $qq), 'customer sees "Quotation ready" with a link');
check($cust->get('index.php?page=print&type=quotation&id=' . $qq)['status'] === 200, 'customer can open their quotation');
$r = $other->get('index.php?page=quote_request');
check(!str_contains($r['body'], 'Retile bathroom floor'), "other customers can't see Nomsa's requests");
$cust->get('index.php?page=quote_request');
$cust->post('index.php?page=quote_request', ['service_type' => 'Tiling', 'description' => 'Tile a swimming pool please'] + $qr);
$qr2 = (int)one('SELECT MAX(request_id) FROM quote_requests');
$owner->get('index.php?page=quote_requests');
$r = $owner->post('index.php?page=quote_requests', ['action' => 'quote_request_decline', 'request_id' => $qr2, 'office_note' => '']);
check(str_contains($r['body'], 'Reason is required'), 'declining needs a reason');
$r = $owner->post('index.php?page=quote_requests', ['action' => 'quote_request_decline', 'request_id' => $qr2, 'office_note' => 'We do not tile swimming pools.']);
check(str_contains($r['body'], 'declined') && one('SELECT status FROM quote_requests WHERE request_id = ?', [$qr2]) === 'Declined', 'office declines a request');
$r = $owner->post('index.php?page=quote_requests', ['action' => 'quote_request_decline', 'request_id' => $qr2, 'office_note' => 'again']);
check(str_contains($r['body'], 'already been answered'), 'a declined request cannot be declined twice');
check(str_contains($cust->get('index.php?page=quote_request')['body'], 'We do not tile swimming pools.'), 'customer sees the reason');
check($plumberQ->post('index.php', ['action' => 'quote_request_decline', 'request_id' => $qr2, 'office_note' => 'x'])['status'] === 403
    && $cust->post('index.php', ['action' => 'quote_request_decline', 'request_id' => $qr2, 'office_note' => 'x'])['status'] === 403, 'only the office can decline');

section('My account: email and phone number');
$r = $cust->get('index.php?page=account');
check(str_contains($r['body'], 'You log in with <b>nomsa@example.test</b>'), 'account page shows the login email');
$em = ['action' => 'email_change', 'email' => 'nomsa.new@example.test', 'current_password' => 'Customer#2026'];
$r = $cust->post('index.php?page=account', ['current_password' => 'wrong'] + $em);
check(str_contains($r['body'], 'current password is incorrect') && (int)one("SELECT COUNT(*) FROM users WHERE email = 'nomsa.new@example.test'") === 0, 'email change needs the current password');
$r = $cust->post('index.php?page=account', ['email' => 'not-an-email'] + $em);
check(str_contains($r['body'], 'not a valid email'), 'invalid email refused');
$r = $cust->post('index.php?page=account', ['email' => 'boss@moroka.co.za'] + $em);
check(str_contains($r['body'], 'are for Moroka Plumbing staff'), 'customers cannot take a staff email');
$r = $cust->post('index.php?page=account', ['email' => 'OTHER@example.test'] + $em);
check(str_contains($r['body'], 'already used by another account'), "can't take another account's email (any letter case)");
$r = $cust->post('index.php?page=account', $em);
check(str_contains($r['body'], 'Your email address is now nomsa.new@example.test')
    && one('SELECT email FROM customers WHERE customer_id = ?', [$nomsaCid]) === 'nomsa.new@example.test', 'customer changes email (account and customer record)');
$chk = new Client($base);
$chk->get('index.php?page=login');
$r = $chk->post('index.php?page=login', ['email' => 'nomsa@example.test', 'password' => 'Customer#2026']);
check(str_contains($r['body'], 'incorrect'), 'old email no longer logs in');
$r = $chk->post('index.php?page=login', ['email' => 'nomsa.new@example.test', 'password' => 'Customer#2026']);
check(str_contains($r['body'], 'Welcome, Nomsa'), 'new email logs in');
$cust->post('index.php?page=account', ['email' => 'nomsa@example.test'] + $em);
check(one("SELECT email FROM users WHERE user_id = (SELECT user_id FROM users WHERE customer_id = ?)", [$nomsaCid]) === 'nomsa@example.test', 'email changed back for later tests');
$plumberQ->get('index.php?page=account');
$r = $plumberQ->post('index.php?page=account', ['action' => 'email_change', 'email_local' => 'thandi@gmail.com', 'current_password' => 'Plumber2#2026']);
check(str_contains($r['body'], 'must end with @moroka.co.za'), 'staff email must stay on the business domain');
$r = $plumberQ->post('index.php?page=account', ['action' => 'email_change', 'email_local' => 'thandi.n', 'current_password' => 'Plumber2#2026']);
check(str_contains($r['body'], 'thandi.n@moroka.co.za') && (int)one("SELECT COUNT(*) FROM users WHERE email = 'thandi.n@moroka.co.za'") === 1, 'plumber changes their business email');
$plumberQ->post('index.php?page=account', ['action' => 'email_change', 'email_local' => 'thandi.nkosi', 'current_password' => 'Plumber2#2026']);
$r = $plumberQ->post('index.php?page=account', ['action' => 'contact_save', 'phone' => 'call me']);
check(str_contains($r['body'], 'may only contain digits'), 'invalid phone refused');
$r = $plumberQ->post('index.php?page=account', ['action' => 'contact_save', 'phone' => '072 111 2222']);
check(str_contains($r['body'], 'phone number has been saved') && one('SELECT phone FROM users WHERE user_id = ?', [$pl2]) === '072 111 2222', 'plumber changes their phone number');
check($cust->post('index.php?page=account', ['action' => 'contact_save', 'phone' => '011 000 0000'])['status'] === 403, 'customers change phone through their profile form');

section('Backups: manual, download, restore test, tamper detection');
$owner->get('index.php?page=backup');
$r = $owner->post('index.php?page=backup', ['action' => 'backup_create']);
check(str_contains($r['body'], 'Backup created') && str_contains($r['body'], 'all match'), 'manual backup + restore test pass', snippet($r['body']));
$backups = list_backups($cfg);
$newest = $backups[0]['name'];
$zip = new ZipArchive();
$zip->open($cfg['storage_path'] . '/backups/' . $newest);
$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
$proofCount = count(glob($cfg['storage_path'] . '/proofs/*.{pdf,png,jpg}', GLOB_BRACE) ?: []);
check(is_array($manifest) && count($manifest['files']) === $proofCount && $proofCount >= 4, 'backup includes every proof-of-payment file', (string)$proofCount);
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
$jobsBefore = (int)one('SELECT COUNT(*) FROM jobs');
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
check((int)one('SELECT COUNT(*) FROM jobs') === $jobsBefore, 'deleted jobs are back');
check(is_file($proofDir . '/' . $proofFile), 'deleted proof-of-payment file is back');
$owner = new Client($base);
$owner->get('index.php?page=login');
$r = $owner->post('index.php?page=login', ['email' => 'owner@moroka.co.za', 'password' => 'Changed#20266']);
check(str_contains($r['body'], 'Good '), 'app works normally after the restore');
$owner->get('index.php?page=job_new');
$r = $owner->post('index.php?page=job_new', ['action' => 'job_save', 'customer_id' => $c1, 'description' => 'After restore job',
    'status' => 'Pending', 'source_channel' => 'Other']);
$nextJob = 'JOB-' . $year . '-' . str_pad((string)($jobsBefore + 1), 4, '0', STR_PAD_LEFT);
check(str_contains($r['body'], "{$nextJob} created"), 'reference numbers continue correctly after a restore', snippet($r['body']));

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
