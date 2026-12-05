<?php
declare(strict_types=1);

/**
 * Unit tests for Weather rate limiting and URL builders.
 *
 * Run: php tests/test_ratelimit.php
 */
require_once __DIR__ . '/../app/Weather.php';

$failures = 0;
function check(bool $cond, string $label): void {
    global $failures;
    if ($cond) { echo "ok:   $label\n"; }
    else { echo "FAIL: $label\n"; $failures++; }
}

// --- URL builders ---
$w = new Weather('203.0.113.9', 'SECRET_KEY', 'https://example.com/api', 'metric');
$geo = $w->geocodeUrl('New York');
check(str_contains($geo, 'https://example.com/api/geo/1.0/direct?q=New%20York'), 'geocodeUrl encodes city + base');
check(str_contains($geo, 'appid=SECRET_KEY'), 'geocodeUrl includes api key');

$oc = $w->oneCallUrl(-1.28, 36.81);
check(str_contains($oc, 'https://example.com/api/data/3.0/onecall?lat=-1.28&lon=36.81'), 'oneCallUrl builds One Call path');
check(str_contains($oc, 'units=metric'), 'oneCallUrl uses metric units');
check(str_contains($oc, 'appid=SECRET_KEY'), 'oneCallUrl includes api key');

$wImp = new Weather('203.0.113.9', 'SECRET_KEY', 'https://example.com/api', 'imperial');
check(str_contains($wImp->oneCallUrl(0, 0), 'units=imperial'), 'oneCallUrl honours imperial units');

// --- Rate limiting: 30 allowed, 31st throws ---
$ip = '198.51.100.23'; // TEST-NET-2, safe fake IP
$rlFile = __DIR__ . '/../var/ratelimit/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $ip) . '.json';
@unlink($rlFile);

$w2 = new Weather($ip);
$threw = false;
try {
    for ($i = 0; $i < 30; $i++) {
        $w2->enforceRateLimit();
    }
    check(true, '30 requests allowed');
} catch (Throwable $e) {
    check(false, '30 requests allowed (threw early: ' . get_class($e) . ')');
}

try {
    $w2->enforceRateLimit(); // 31st
} catch (RateLimitExceededException $e) {
    $threw = true;
}
check($threw, '31st request throws RateLimitExceededException');

// Clean up the rate-limit file we created.
@unlink($rlFile);

// --- Concurrency: N parallel processes hammering the same IP must never
// let more than RATE_LIMIT_MAX total requests through (regression test for
// the read-then-write race in enforceRateLimit()'s file-based counter). ---
$concurrentIp = '198.51.100.99'; // TEST-NET-2, distinct from the IP above
$rlFile2 = __DIR__ . '/../var/ratelimit/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $concurrentIp) . '.json';
@unlink($rlFile2);

$workers        = 8;
$attemptsEach   = 6; // 8 * 6 = 48 attempts, comfortably over the 30 limit
$procs          = [];
$pipes          = [];
for ($i = 0; $i < $workers; $i++) {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/_rate_limit_worker.php', $concurrentIp, (string)$attemptsEach],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $procPipes
    );
    if (is_resource($proc)) {
        $procs[] = $proc;
        $pipes[] = $procPipes[1];
    }
}

$totalAccepted = 0;
foreach ($pipes as $i => $pipe) {
    $out = stream_get_contents($pipe);
    fclose($pipe);
    proc_close($procs[$i]);
    if (preg_match('/accepted:(\d+)/', (string)$out, $m)) {
        $totalAccepted += (int)$m[1];
    }
}

check(count($procs) === $workers, 'all concurrent workers launched');
check(
    $totalAccepted === Weather::RATE_LIMIT_MAX,
    "concurrent requests across $workers processes accept exactly " . Weather::RATE_LIMIT_MAX
        . ' total (got ' . $totalAccepted . ')'
);

@unlink($rlFile2);

// --- clientIp(): trusted-proxy resolution (security-critical; it decides the
// per-IP rate-limit key, so a bug here is both a spoofing and a DoS risk).
// These tests drive the public static clientIp() by manipulating $_SERVER and
// the TRUSTED_PROXIES env var, with no network involved. ---
$origServer  = $_SERVER;
$origTrusted = getenv('TRUSTED_PROXIES');

function setServerVars(array $overrides): void {
    foreach ($overrides as $k => $v) {
        if ($v === null) { unset($_SERVER[$k]); }
        else { $_SERVER[$k] = $v; }
    }
}

// No trusted proxies configured -> REMOTE_ADDR wins; XFF/X-Real-IP are ignored.
putenv('TRUSTED_PROXIES=');
setServerVars(['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '203.0.113.5', 'clientIp: no trusted proxies -> REMOTE_ADDR wins over XFF');

// Trusted immediate peer, single client in XFF -> that client is returned.
putenv('TRUSTED_PROXIES=10.0.0.1');
setServerVars(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '198.51.100.7', 'clientIp: trusted peer -> client from X-Forwarded-For');

// A spoofed leftmost XFF entry must not override the address the proxy recorded.
setServerVars(['HTTP_X_FORWARDED_FOR' => '9.9.9.9, 198.51.100.8']);
check(Weather::clientIp() === '198.51.100.8', 'clientIp: spoofed leftmost XFF entry is ignored');

// Multiple trusted proxy hops are skipped when walking right-to-left.
putenv('TRUSTED_PROXIES=10.0.0.1,10.0.0.2');
setServerVars(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 10.0.0.1', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '198.51.100.9', 'clientIp: multiple trusted hops are skipped');

// X-Real-IP is used when there is no X-Forwarded-For.
putenv('TRUSTED_PROXIES=10.0.0.1');
setServerVars(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => null, 'HTTP_X_REAL_IP' => '198.51.100.10']);
check(Weather::clientIp() === '198.51.100.10', 'clientIp: falls back to X-Real-IP when XFF is absent');

// An untrusted peer cannot spoof its client IP via XFF.
setServerVars(['REMOTE_ADDR' => '203.0.113.20', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '203.0.113.20', 'clientIp: untrusted peer -> XFF is ignored');

// Reserved-range (TEST-NET) client IPs are valid and must be accepted (regression #11).
setServerVars(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.5', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '192.0.2.5', 'clientIp: reserved-range client IP is accepted');

// IPv6 trusted proxy is matched across equivalent textual forms (zero compression).
putenv('TRUSTED_PROXIES=2001:db8::1');
setServerVars(['REMOTE_ADDR' => '2001:db8:0:0:0:0:0:1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.11', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '198.51.100.11', 'clientIp: IPv6 trusted proxy matched across textual forms');

// When every XFF hop is a trusted proxy, fall back to REMOTE_ADDR.
putenv('TRUSTED_PROXIES=10.0.0.1');
setServerVars(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1', 'HTTP_X_REAL_IP' => null]);
check(Weather::clientIp() === '10.0.0.1', 'clientIp: all-trusted XFF falls back to REMOTE_ADDR');

// Restore the globals we mutated so later tests are unaffected.
$_SERVER = $origServer;
if ($origTrusted === false) { putenv('TRUSTED_PROXIES='); }
else { putenv('TRUSTED_PROXIES=' . $origTrusted); }

echo "\n" . ($failures === 0 ? "ALL RATE-LIMIT TESTS PASSED\n" : "$failures FAILURE(S)\n");
exit($failures === 0 ? 0 : 1);