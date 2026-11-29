<?php
declare(strict_types=1);

/**
 * End-to-end API tests.   Run:  php tests/run.php
 *
 * Starts a throwaway PHP server with its own temporary SQLite database and a
 * test-only desk passcode, then drives the real HTTP API with cURL
 * (separate cookie jars = separate visitors). Exits with code 1 on any failure.
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/outage-tests-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$dbFile = $tmp . '/test.sqlite';
$passcode = 'test-desk-passcode';
$port = random_int(20000, 39000);
$base = "http://127.0.0.1:$port";

$env = array_merge(getenv(), [
    'DB_PATH' => $dbFile, 'DESK_PASSCODE' => $passcode, 'VERIFY_THRESHOLD' => '3', 'DUPLICATE_WINDOW_HOURS' => '6',
]);

// 1. seed the temporary database
$seed = proc_open([PHP_BINARY, $root . '/db/seed.php', '--reset'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
stream_get_contents($pipes[1]);
proc_close($seed);

// 2. start the server
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $tmp . '/server.log', 'w'], 2 => ['file', $tmp . '/server.log', 'w']],
    $sp, $root, $env
);
register_shutdown_function(function () use ($server, $tmp) {
    proc_terminate($server);
    foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($tmp);
});
for ($i = 0; $i < 50; $i++) {
    $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($s) { fclose($s); break; }
    usleep(100000);
}

/* ---------- tiny HTTP client (one cookie jar per visitor) ---------- */
final class Client
{
    public string $csrf = '';
    private string $jar;
    public function __construct(private string $base, string $tmp)
    {
        $this->jar = $tmp . '/jar-' . bin2hex(random_bytes(4));
        $this->boot();
    }
    public function boot(): void
    {
        $r = $this->req('GET', '/api.php/session');
        $this->csrf = $r['json']['csrfToken'];
    }
    /** @return array{status:int,json:mixed,raw:string} */
    public function req(string $method, string $path, mixed $body = null, ?string $csrf = null, string $ctype = 'application/json'): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['Accept: application/json'];
        $token = $csrf ?? $this->csrf;
        if ($method !== 'GET' && $token !== '') {
            $headers[] = 'X-CSRF-Token: ' . $token;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: ' . $ctype;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'json' => json_decode($raw, true), 'raw' => $raw];
    }
}

/* ---------- tiny test framework ---------- */
$results = [];
$failed = 0;
function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}
function test(string $name, callable $fn): void
{
    global $results, $failed;
    try {
        $fn();
        $results[] = ['PASS', $name, ''];
        echo "  PASS  $name\n";
    } catch (Throwable $e) {
        $failed++;
        $results[] = ['FAIL', $name, $e->getMessage()];
        echo "  FAIL  $name\n        -> " . $e->getMessage() . "\n";
    }
}
function iso(int $minutesAgo): string
{
    return gmdate('Y-m-d\TH:i:s\Z', time() - $minutesAgo * 60);
}
function validReport(array $over = []): array
{
    return array_merge([
        'zone' => 'C', 'reporter_name' => 'Test Reporter', 'email' => 'tester@example.com', 'started_at' => iso(20),
        'severity' => 'full', 'services' => ['water'], 'description' => 'Power is out across the whole street.',
    ], $over);
}

$A = new Client($base, $tmp);   // reporter
$B = new Client($base, $tmp);   // another visitor
$C = new Client($base, $tmp);   // a third visitor
$D = new Client($base, $tmp);   // utility desk
$state = [];

echo "Running API tests against $base\n\n";

/* ---- Validation: invalid / missing input ---- */
test('01 Missing input is rejected with field errors (422)', function () use ($A) {
    $r = $A->req('POST', '/api.php/outages', new stdClass());
    check($r['status'] === 422, 'expected 422, got ' . $r['status']);
    $f = $r['json']['error']['fields'] ?? [];
    foreach (['zone', 'reporter_name', 'severity', 'description', 'started_at'] as $k) {
        check(isset($f[$k]), "missing error for field $k");
    }
});

test('02 Invalid values rejected: future time, bad zone/email/service, short text', function () use ($A) {
    $r = $A->req('POST', '/api.php/outages', validReport([
        'zone' => 'Z', 'email' => 'not-an-email', 'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200),
        'services' => ['teleporter'], 'description' => 'short',
    ]));
    check($r['status'] === 422, 'expected 422, got ' . $r['status']);
    $f = $r['json']['error']['fields'];
    foreach (['zone', 'email', 'started_at', 'services', 'description'] as $k) {
        check(isset($f[$k]), "missing error for field $k");
    }
});

/* ---- Create / read ---- */
test('03 Valid report is created (201) and owned by the creator', function () use ($A, &$state) {
    $r = $A->req('POST', '/api.php/outages', validReport());
    check($r['status'] === 201, 'expected 201, got ' . $r['status'] . ' ' . $r['raw']);
    $d = $r['json']['data'];
    check($d['status'] === 'reported' && $d['confirmations'] === 1 && $d['mine'] === true, 'unexpected new report state');
    check($d['email'] === 'tester@example.com', 'owner should see own email');
    $state['id'] = $d['id'];
});

/* ---- Successful update ---- */
test('04 Owner can update their report; change is persisted and logged', function () use ($A, &$state) {
    $id = $state['id'];
    $r = $A->req('PUT', "/api.php/outages/$id", [
        'reporter_name' => 'Test Reporter', 'email' => '', 'severity' => 'partial', 'services' => ['water', 'lifts'],
        'description' => 'Updated: only two buildings are affected now.',
    ]);
    check($r['status'] === 200, 'expected 200, got ' . $r['status'] . ' ' . $r['raw']);
    $g = $A->req('GET', "/api.php/outages/$id");
    $d = $g['json']['data'];
    check($d['severity'] === 'partial' && str_starts_with($d['description'], 'Updated:'), 'update was not persisted');
    check(count($d['services']) === 2, 'services not replaced');
    check(end($d['timeline'])['type'] === 'note', 'edit not recorded in timeline');
});

/* ---- Protections: CSRF ---- */
test('05 CSRF: missing or wrong token is rejected (403)', function () use ($A, &$state) {
    $id = $state['id'];
    $r1 = $A->req('DELETE', "/api.php/outages/$id", null, '');
    check($r1['status'] === 403 && $r1['json']['error']['code'] === 'csrf_failed', 'missing token accepted');
    $r2 = $A->req('POST', '/api.php/outages', validReport(), 'wrong-token');
    check($r2['status'] === 403, 'wrong token accepted');
    $still = $A->req('GET', "/api.php/outages/$id");
    check($still['status'] === 200, 'report vanished after rejected delete');
});

/* ---- Protections: ownership and role ---- */
test('06 Ownership: another visitor cannot edit or delete (403) and cannot see email', function () use ($B, &$state) {
    $id = $state['id'];
    $put = $B->req('PUT', "/api.php/outages/$id", [
        'reporter_name' => 'Hacker', 'severity' => 'full', 'services' => [], 'description' => 'Taking over this report now.',
    ]);
    check($put['status'] === 403, 'PUT by non-owner returned ' . $put['status']);
    $del = $B->req('DELETE', "/api.php/outages/$id");
    check($del['status'] === 403, 'DELETE by non-owner returned ' . $del['status']);
    $g = $B->req('GET', "/api.php/outages/$id")['json']['data'];
    check($g['email'] === null && $g['mine'] === false, 'email leaked to another visitor');
});

test('07 Role: status updates require the utility desk (403 for visitors)', function () use ($A, $B, &$state) {
    $id = $state['id'];
    foreach ([$A, $B] as $who) {
        $r = $who->req('POST', "/api.php/outages/$id/updates", ['status' => 'crew', 'note' => 'I am the crew now']);
        check($r['status'] === 403 && $r['json']['error']['code'] === 'forbidden', 'visitor could post a desk update');
    }
});

test('08 Desk sign-in: wrong passcode 401, correct passcode 200', function () use ($D, $passcode) {
    $bad = $D->req('POST', '/api.php/login', ['passcode' => 'nope']);
    check($bad['status'] === 401, 'wrong passcode returned ' . $bad['status']);
    $ok = $D->req('POST', '/api.php/login', ['passcode' => $passcode]);
    check($ok['status'] === 200 && $ok['json']['role'] === 'desk', 'valid passcode rejected');
    $D->csrf = $ok['json']['csrfToken'];                 // token is rotated at login
    check($D->req('GET', '/api.php/session')['json']['role'] === 'desk', 'session did not keep role');
});

/* ---- Confirmation & auto-verification ---- */
test('09 Confirmations: one per visitor (409 on repeat); threshold auto-verifies', function () use ($B, $C, &$state) {
    $id = $state['id'];
    $r1 = $B->req('POST', "/api.php/outages/$id/confirm", new stdClass());
    check($r1['status'] === 200 && $r1['json']['data']['confirmations'] === 2, 'first confirm failed');
    $r2 = $B->req('POST', "/api.php/outages/$id/confirm", new stdClass());
    check($r2['status'] === 409 && $r2['json']['error']['code'] === 'already_confirmed', 'repeat confirm allowed');
    $r3 = $C->req('POST', "/api.php/outages/$id/confirm", new stdClass());
    check($r3['json']['data']['status'] === 'verified', 'not auto-verified at threshold (3)');
});

test('10 Verified reports can no longer be edited by the owner (403)', function () use ($A, &$state) {
    $id = $state['id'];
    $r = $A->req('PUT', "/api.php/outages/$id", [
        'reporter_name' => 'Test Reporter', 'severity' => 'full', 'services' => [], 'description' => 'Trying to edit after verification.',
    ]);
    check($r['status'] === 403, 'edit after verification returned ' . $r['status']);
});

/* ---- Desk workflow ---- */
test('11 Desk update: forward status + estimate accepted; backwards move and bad estimate rejected', function () use ($D, &$state) {
    $id = $state['id'];
    $etr = gmdate('Y-m-d\TH:i:s\Z', time() + 5400);
    $ok = $D->req('POST', "/api.php/outages/$id/updates", ['status' => 'crew', 'note' => 'Crew dispatched.', 'etr_at' => $etr, 'etr_note' => 'Line fault']);
    check($ok['status'] === 200 && $ok['json']['data']['status'] === 'crew' && $ok['json']['data']['etrAt'] === $etr, 'desk update not applied: ' . $ok['raw']);
    $back = $D->req('POST', "/api.php/outages/$id/updates", ['status' => 'reported', 'note' => 'Going back']);
    check($back['status'] === 422 && isset($back['json']['error']['fields']['status']), 'backwards status accepted');
    $badEtr = $D->req('POST', "/api.php/outages/$id/updates", ['note' => 'bad time', 'etr_at' => '2001-01-01T00:00:00Z']);
    check($badEtr['status'] === 422 && isset($badEtr['json']['error']['fields']['etr_at']), 'estimate before start accepted');
    $noNote = $D->req('POST', "/api.php/outages/$id/updates", ['status' => 'crew']);
    check($noNote['status'] === 422 && isset($noNote['json']['error']['fields']['note']), 'missing note accepted');
});

/* ---- Duplicates ---- */
test('12 Duplicate report in same zone is flagged (409); allowed when confirmed', function () use ($B) {
    $first = $B->req('POST', '/api.php/outages', validReport(['zone' => 'D', 'started_at' => iso(25)]));
    // zone D already has an active seeded report started ~30 minutes ago
    check($first['status'] === 409 && $first['json']['error']['code'] === 'duplicate', 'duplicate not detected: ' . $first['status']);
    check(isset($first['json']['error']['existing']['id']), 'duplicate response lacks existing report');
    $second = $B->req('POST', '/api.php/outages', validReport(['zone' => 'D', 'started_at' => iso(25), 'allow_duplicate' => true]));
    check($second['status'] === 201, 'allow_duplicate ignored');
});

/* ---- Injection safety ---- */
test('13 SQL-injection text and LIKE wildcards are treated as literal search text', function () use ($A) {
    $total = $A->req('GET', '/api.php/outages')['json']['meta']['total'];
    $inj = $A->req('GET', '/api.php/outages?q=' . rawurlencode("' OR 1=1 --"));
    check($inj['status'] === 200 && $inj['json']['meta']['count'] === 0, 'injection string matched rows');
    $pct = $A->req('GET', '/api.php/outages?q=' . rawurlencode('%'));
    check($pct['status'] === 200 && $pct['json']['meta']['count'] === 0, '% acted as a wildcard');
    check($A->req('GET', '/api.php/outages')['json']['meta']['total'] === $total, 'row count changed');
});

test('14 HTML in user text is stored raw but emitted escaped (\\u003C) in JSON and HTML', function () use ($A, $base) {
    $payload = '<script>alert(1)</script> <img src=x onerror=alert(2)>';
    $r = $A->req('POST', '/api.php/outages', validReport(['zone' => 'B', 'started_at' => iso(5), 'description' => $payload, 'allow_duplicate' => true]));
    check($r['status'] === 201, 'create failed: ' . $r['raw']);
    $escaped = '\\' . 'u003Cscript\\' . 'u003E';          // the 12 characters  <script>
    check(!str_contains($r['raw'], '<script>'), 'JSON contains a raw script tag');
    check(str_contains($r['raw'], $escaped), 'JSON does not use \\u003C escapes: ' . substr($r['raw'], 0, 200));
    check($r['json']['data']['description'] === $payload, 'text was altered instead of being encoded on output');
    $html = (string) file_get_contents($base . '/index.php');   // server-rendered <noscript> list
    check(!str_contains($html, '<script>alert(1)'), 'raw script tag appeared in page HTML');
});

/* ---- Delete & cascade ---- */
test('15 Desk can delete any report (204); it is gone (404) and child rows cascade', function () use ($D, $dbFile, &$state) {
    $id = $state['id'];
    $del = $D->req('DELETE', "/api.php/outages/$id");
    check($del['status'] === 204, 'delete returned ' . $del['status']);
    check($D->req('GET', "/api.php/outages/$id")['status'] === 404, 'report still readable');
    $pdo = new PDO('sqlite:' . $dbFile);
    foreach (['confirmations', 'timeline_events', 'outage_services'] as $t) {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM $t WHERE outage_id = " . (int) $id)->fetchColumn();
        check($n === 0, "orphan rows left in $t");
    }
});

test('16 Owner can delete their own un-verified report (204)', function () use ($B) {
    $c = $B->req('POST', '/api.php/outages', validReport(['zone' => 'A', 'started_at' => iso(10), 'allow_duplicate' => true]));
    $id = $c['json']['data']['id'];
    check($c['json']['data']['can']['delete'] === true, 'owner lacks delete permission flag');
    check($B->req('DELETE', "/api.php/outages/$id")['status'] === 204, 'owner delete failed');
});

/* ---- Protocol errors ---- */
test('17 Protocol errors: bad filter 422, unknown route 404, wrong method 405, bad JSON 400, wrong type 415', function () use ($A) {
    check($A->req('GET', '/api.php/outages?zone=ZZ')['status'] === 422, 'invalid filter accepted');
    check($A->req('GET', '/api.php/outages?sort=' . rawurlencode('name;DROP TABLE outages'))['status'] === 422, 'invalid sort accepted');
    check($A->req('GET', '/api.php/nothing')['status'] === 404, 'unknown route not 404');
    check($A->req('GET', '/api.php/outages/abc')['status'] === 404, 'non-numeric id not 404');
    check($A->req('GET', '/api.php/outages/999999')['status'] === 404, 'missing report not 404');
    check($A->req('PATCH', '/api.php/outages')['status'] === 403 || $A->req('PATCH', '/api.php/outages')['status'] === 405, 'unexpected PATCH result');
    check($A->req('POST', '/api.php/outages', '{not json')['status'] === 400, 'bad JSON not 400');
    check($A->req('POST', '/api.php/outages', 'zone=A', null, 'application/x-www-form-urlencoded')['status'] === 415, 'form post not 415');
});

test('18 Login lock-out after repeated wrong passcodes (429)', function () use ($base, $tmp) {
    $X = new Client($base, $tmp);
    $last = 0;
    for ($i = 0; $i < 6; $i++) {
        $last = $X->req('POST', '/api.php/login', ['passcode' => 'wrong' . $i])['status'];
    }
    check($last === 429, 'expected 429 after repeated failures, got ' . $last);
    $good = $X->req('POST', '/api.php/login', ['passcode' => 'test-desk-passcode']);
    check($good['status'] === 429, 'correct passcode accepted while locked');
});

test('19 Filters: zone, status, service and sort return correct subsets', function () use ($A) {
    $zoneA = $A->req('GET', '/api.php/outages?zone=A')['json']['data'];
    check(count($zoneA) >= 2 && array_unique(array_map(fn($r) => $r['zone']['code'], $zoneA)) === ['A'], 'zone filter wrong');
    $restored = $A->req('GET', '/api.php/outages?status=restored')['json']['data'];
    check(count($restored) === 3, 'expected 3 restored seed reports, got ' . count($restored));
    $medical = $A->req('GET', '/api.php/outages?service=medical')['json']['data'];
    check(count($medical) === 1 && $medical[0]['zone']['code'] === 'E', 'service filter wrong');
    $conf = $A->req('GET', '/api.php/outages?sort=confirmed')['json']['data'];
    check($conf[0]['confirmations'] >= $conf[count($conf) - 1]['confirmations'], 'confirmed sort wrong');
});

$pass = count(array_filter($results, fn($r) => $r[0] === 'PASS'));
echo "\n$pass of " . count($results) . " tests passed.\n";
exit($failed ? 1 : 0);
