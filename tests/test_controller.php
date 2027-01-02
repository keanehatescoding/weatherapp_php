<?php
declare(strict_types=1);

/**
 * Controller-level integration test for logic.php using the built-in PHP
 * server. Exercises routing, CSRF, validation and config-error paths without
 * touching the real OpenWeatherMap API.
 *
 * Run: php tests/test_controller.php
 */

$failures = 0;
function check(bool $cond, string $label): void {
    global $failures;
    if ($cond) { echo "ok:   $label\n"; }
    else { echo "FAIL: $label\n"; $failures++; }
}

// Start a throwaway server (array command => no shell, so proc_terminate
// kills it directly and no zombie php -S is left running).
$port = 8851;
$root = dirname(__DIR__); // project root (not tests/)
$proc = proc_open(
    ['php', '-S', '127.0.0.1:' . $port, '-t', $root],
    [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ],
    $pipes
);
if (!is_resource($proc)) {
    echo "FAIL: could not start server\n";
    exit(1);
}
register_shutdown_function(static function () use ($proc) {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
});

// Wait for the server to accept connections (max ~5s).
$ready = false;
for ($i = 0; $i < 25; $i++) {
    $ch = curl_init("http://127.0.0.1:$port/csrf.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1]);
    $out = curl_exec($ch);
    curl_close($ch);
    if ($out !== false) { $ready = true; break; }
    usleep(200000);
}
if (!$ready) {
    echo "FAIL: server did not start\n";
    proc_terminate($proc);
    proc_close($proc);
    exit(1);
}

$base = "http://127.0.0.1:$port";
$cookie = sys_get_temp_dir() . '/weatherapp_ctrl_cookie.txt';
@unlink($cookie);

function req(string $base, string $cookie, string $method, string $path, array $post = []): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_COOKIEJAR      => $cookie,
        CURLOPT_COOKIEFILE     => $cookie,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CUSTOMREQUEST  => $method,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    // Split headers/body on first blank line.
    $parts = explode("\r\n\r\n", $resp, 2);
    $body  = $parts[1] ?? $parts[0];
    return [$code, $body];
}

function tokenFor(string $base, string $cookie): ?string {
    $ch = curl_init($base . '/csrf.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie]);
    $json = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($json, true);
    return $data['token'] ?? null;
}

// 1) GET -> 405
[$code, $body] = req($base, $cookie, 'GET', '/logic.php');
check($code === 405, 'GET /logic.php returns 405');

// 2) POST without CSRF -> 403
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => 'Nairobi']);
check($code === 403, 'POST without CSRF token returns 403');

// 2b) No-JS path: index.php embeds a CSRF token server-side, so a plain
//     full-page form POST (no X-Requested-With) can pass the CSRF check.
[$code, $body] = req($base, $cookie, 'GET', '/');
check($code === 200, 'GET / serves the search page');
$embeddedToken = preg_match('/name="csrf"[^>]*value="([^"]+)"/', $body, $m) === 1 ? $m[1] : null;
check($embeddedToken !== null && $embeddedToken !== '', 'search page embeds a CSRF token for the no-JS form');
if ($embeddedToken !== null) {
    [$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => 'Nairobi', 'csrf' => $embeddedToken]);
    check(
        $code === 400 && str_contains($body, 'API key is not configured'),
        'no-JS full-page POST passes the CSRF check'
    );
}

// 2c) The token-bearing search page must not be cacheable and must carry
//     the same security headers logic.php sends on its full-page responses.
$ch = curl_init($base . '/');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_COOKIEJAR      => $cookie,
    CURLOPT_COOKIEFILE     => $cookie,
]);
$headerResp = curl_exec($ch);
curl_close($ch);
$headerBlock = '';
if (is_string($headerResp)) {
    $headerParts = explode("\r\n\r\n", $headerResp, 2);
    $headerBlock = $headerParts[0] ?? '';
}
check(stripos($headerBlock, 'Cache-Control: no-store') !== false, 'search page sends Cache-Control: no-store');
check(stripos($headerBlock, 'X-Content-Type-Options: nosniff') !== false, 'search page sends X-Content-Type-Options: nosniff');
check(stripos($headerBlock, 'X-Frame-Options: DENY') !== false, 'search page sends X-Frame-Options: DENY');
check(stripos($headerBlock, "Content-Security-Policy: default-src 'self'") !== false, 'search page sends a self-only CSP');

// 2d) csrf.php and AJAX JSON responses must also carry the security headers
//     (README: "emitted on every response").
$ch = curl_init($base . '/csrf.php');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_COOKIEJAR      => $cookie,
    CURLOPT_COOKIEFILE     => $cookie,
]);
$csrfResp = curl_exec($ch);
curl_close($ch);
$csrfHeaders = '';
if (is_string($csrfResp)) {
    $csrfParts = explode("\r\n\r\n", $csrfResp, 2);
    $csrfHeaders = $csrfParts[0] ?? '';
}
check(stripos($csrfHeaders, 'X-Content-Type-Options: nosniff') !== false, 'csrf.php sends X-Content-Type-Options: nosniff');
check(stripos($csrfHeaders, 'X-Frame-Options: DENY') !== false, 'csrf.php sends X-Frame-Options: DENY');
check(stripos($csrfHeaders, "Content-Security-Policy: default-src 'none'") !== false, 'csrf.php sends a restrictive CSP');
check(stripos($csrfHeaders, 'Cache-Control: no-store') !== false, 'csrf.php sends Cache-Control: no-store');

$ch = curl_init($base . '/logic.php');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_CUSTOMREQUEST  => 'GET',
    CURLOPT_HTTPHEADER     => ['X-Requested-With: XMLHttpRequest'],
    CURLOPT_COOKIEJAR      => $cookie,
    CURLOPT_COOKIEFILE     => $cookie,
]);
$ajaxResp = curl_exec($ch);
$ajaxCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$ajaxHeaders = '';
$ajaxBody = '';
if (is_string($ajaxResp)) {
    $ajaxParts = explode("\r\n\r\n", $ajaxResp, 2);
    $ajaxHeaders = $ajaxParts[0] ?? '';
    $ajaxBody = $ajaxParts[1] ?? $ajaxParts[0];
}
check($ajaxCode === 405, 'AJAX GET /logic.php returns 405');
check(stripos($ajaxHeaders, 'X-Content-Type-Options: nosniff') !== false, 'AJAX error response sends X-Content-Type-Options: nosniff');
check(stripos($ajaxHeaders, 'X-Frame-Options: DENY') !== false, 'AJAX error response sends X-Frame-Options: DENY');
check(stripos($ajaxHeaders, "Content-Security-Policy: default-src 'none'") !== false, 'AJAX error response sends a restrictive CSP');
check(str_contains($ajaxBody, '"status":405'), 'AJAX error response is JSON with status');

// Get a valid token for the rest.
$token = tokenFor($base, $cookie);

// 2d) Array-valued fields are rejected cleanly, not with a 500.
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => 'Nairobi', 'csrf' => [$token]]);
check($code === 403, 'array-valued csrf field returns 403, not 500');
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => ['Nairobi'], 'csrf' => $token]);
check($code === 400 && str_contains($body, 'You must enter a city'), 'array-valued city field returns 400, not 500');
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => ['Nairobi'], 'lat' => '12.34', 'lon' => '56.78', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'You must enter a city'), 'array-valued city is rejected even with valid coordinates');

// 3) POST empty city -> 400 + message
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => '', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'You must enter a city'), 'empty city rejected with 400');

// 4) POST invalid city (digits) -> 400 + message
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => 'City123', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'Invalid city name'), 'invalid city rejected with 400');

// 5) POST valid city, no API key -> 400 + config message (no key leaked)
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['city' => 'Nairobi', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'API key is not configured'), 'missing API key surfaced safely');
check(!str_contains($body, '* your API key'), 'API key placeholder not echoed to user');

// 6) POST lat/lon (geolocation) without a city -> reaches API-key check,
//    not the "enter a city" requirement.
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['lat' => '12.34', 'lon' => '56.78', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'API key is not configured'), 'geolocation (lat/lon) skips city requirement');
check(!str_contains($body, 'You must enter a city'), 'geolocation path does not ask for a city');

// 7) POST out-of-range coords -> falls back to the city requirement.
[$code, $body] = req($base, $cookie, 'POST', '/logic.php', ['lat' => '999', 'lon' => '999', 'csrf' => $token]);
check($code === 400 && str_contains($body, 'You must enter a city'), 'invalid coordinates fall back to city requirement');

// 8) Happy path via stub API: metric wind uses m/s, imperial uses mph.
$stubPort = 8852;
$stubProc = proc_open(
    ['php', '-S', '127.0.0.1:' . $stubPort, '-t', $root . '/tests', $root . '/tests/stub-api.php'],
    [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ],
    $pipes2
);
if (!is_resource($stubProc)) {
    echo "FAIL: could not start stub server\n";
    proc_terminate($proc);
    proc_close($proc);
    @unlink($cookie);
    exit(1);
}
register_shutdown_function(static function () use ($stubProc) {
    if (is_resource($stubProc)) {
        @proc_terminate($stubProc);
        @proc_close($stubProc);
    }
});

$stubReady = false;
for ($i = 0; $i < 25; $i++) {
    $ch = curl_init("http://127.0.0.1:$stubPort/geo/1.0/direct?q=Nairobi&appid=x");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1]);
    $out = curl_exec($ch);
    curl_close($ch);
    if ($out !== false) { $stubReady = true; break; }
    usleep(200000);
}
check($stubReady, 'stub server started for controller happy-path test');

$ctlPort = 8853;
$ctlEnv = array_merge($_ENV, $_SERVER, [
    'OPENWEATHERMAP_API_KEY'  => 'TEST_KEY',
    'OPENWEATHERMAP_BASE_URL' => 'http://127.0.0.1:' . $stubPort,
]);
// proc_open env must be string=>string
$ctlEnv = array_filter($ctlEnv, static fn($v) => is_string($v));
$ctlProc = proc_open(
    ['php', '-S', '127.0.0.1:' . $ctlPort, '-t', $root],
    [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ],
    $pipes3,
    null,
    $ctlEnv
);
if (!is_resource($ctlProc)) {
    echo "FAIL: could not start controller stub server\n";
    proc_terminate($proc);
    proc_close($proc);
    proc_terminate($stubProc);
    proc_close($stubProc);
    @unlink($cookie);
    exit(1);
}
register_shutdown_function(static function () use ($ctlProc) {
    if (is_resource($ctlProc)) {
        @proc_terminate($ctlProc);
        @proc_close($ctlProc);
    }
});

$ctlReady = false;
for ($i = 0; $i < 25; $i++) {
    $ch = curl_init("http://127.0.0.1:$ctlPort/csrf.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1]);
    $out = curl_exec($ch);
    curl_close($ch);
    if ($out !== false) { $ctlReady = true; break; }
    usleep(200000);
}
check($ctlReady, 'controller server with stub API started');

$ctlBase = "http://127.0.0.1:$ctlPort";
$ctlCookie = sys_get_temp_dir() . '/weatherapp_ctrl_stub_cookie.txt';
@unlink($ctlCookie);
$ctlToken = tokenFor($ctlBase, $ctlCookie);

[$code, $body] = req($ctlBase, $ctlCookie, 'POST', '/logic.php', ['city' => 'Nairobi', 'csrf' => $ctlToken, 'unit' => 'metric']);
check($code === 200, 'stub happy path (metric) returns 200');
check(str_contains($body, '3.5 m/s'), 'metric wind speed uses m/s');

[$code, $body] = req($ctlBase, $ctlCookie, 'POST', '/logic.php', ['city' => 'Nairobi', 'csrf' => $ctlToken, 'unit' => 'imperial']);
check($code === 200, 'stub happy path (imperial) returns 200');
check(str_contains($body, '3.5 mph'), 'imperial wind speed uses mph');
check(!str_contains($body, '3.5 m/s'), 'imperial response does not show m/s');

[$code, $body] = req($ctlBase, $ctlCookie, 'POST', '/logic.php', ['city' => 'UpstreamDown', 'csrf' => $ctlToken]);
check($code === 502, 'provider outage returns 502');
check(str_contains($body, 'temporarily unavailable'), 'provider outage shows the user-safe message');

[$code, $body] = req($ctlBase, $ctlCookie, 'POST', '/logic.php', ['city' => 'HtmlError', 'csrf' => $ctlToken]);
check($code === 502 && str_contains($body, 'temporarily unavailable'), 'non-JSON provider error returns 502, not a generic 500');

[$code, $body] = req($ctlBase, $ctlCookie, 'POST', '/logic.php', ['city' => 'Forbidden', 'csrf' => $ctlToken]);
check($code === 400 && str_contains($body, 'temporarily unavailable'), 'other provider 4xx stays 400');

proc_terminate($ctlProc);
proc_close($ctlProc);
@unlink($ctlCookie);
proc_terminate($stubProc);
proc_close($stubProc);

proc_terminate($proc);
proc_close($proc);
@unlink($cookie);

echo "\n" . ($failures === 0 ? "ALL CONTROLLER TESTS PASSED\n" : "$failures FAILURE(S)\n");
exit($failures === 0 ? 0 : 1);