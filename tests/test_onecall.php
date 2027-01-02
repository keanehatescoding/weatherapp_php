<?php
declare(strict_types=1);

/**
 * Integration test for the One Call 3.0 flow (geocode + one call) without
 * network or real API keys. Boots a local PHP router serving tests/stub-api.php.
 *
 * Run: php tests/test_onecall.php
 */
require_once __DIR__ . '/../app/Weather.php';
require_once __DIR__ . '/../Hourly.php';
require_once __DIR__ . '/../Alerts.php';

$failures = 0;
function check(bool $cond, string $label): void {
    global $failures;
    if ($cond) { echo "ok:   $label\n"; }
    else { echo "FAIL: $label\n"; $failures++; }
}

$port = 8807;
$testsDir = __DIR__;
$base = "http://127.0.0.1:$port";

// Router script makes every request land in stub-api.php.
$proc = proc_open(
    ['php', '-S', "127.0.0.1:$port", '-t', $testsDir, $testsDir . '/stub-api.php'],
    [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ],
    $pipes
);
if (!is_resource($proc)) {
    echo "FAIL: could not start stub router\n";
    exit(1);
}
register_shutdown_function(static function () use ($proc) {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
});

// Wait for readiness.
$ready = false;
for ($i = 0; $i < 25; $i++) {
    $ch = curl_init("$base/geo/1.0/direct?q=Nairobi&appid=x");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1]);
    $body = curl_exec($ch);
    curl_close($ch);
    if ($body !== false) { $ready = true; break; }
    usleep(200000);
}
if (!$ready) {
    echo "FAIL: stub router not reachable\n";
    proc_terminate($proc);
    proc_close($proc);
    exit(1);
}

$weather = new Weather('203.0.113.9', 'TEST_KEY', $base, 'metric');

// 1) URL builders point at the right endpoints + units.
check(str_contains($weather->geocodeUrl('Paris'), '/geo/1.0/direct?q=Paris'), 'geocodeUrl targets geocoding API');
check(str_contains($weather->oneCallUrl(-1.2, 36.8), '/data/3.0/onecall?lat=-1.2&lon=36.8'), 'oneCallUrl targets One Call 3.0');
parse_str((string) parse_url($weather->oneCallUrl(-1.2, 36.8), PHP_URL_QUERY), $oneCallQuery);
check(($oneCallQuery['exclude'] ?? null) === 'minutely', 'oneCallUrl excludes exactly minutely (keeps hourly + alerts)');
check(str_contains($weather->oneCallUrl(-1.2, 36.8), 'units=metric'), 'oneCallUrl honours metric units');
$wImp = new Weather('203.0.113.9', 'TEST_KEY', $base, 'imperial');
check(str_contains($wImp->oneCallUrl(0, 0), 'units=imperial'), 'oneCallUrl honours imperial units');

// 2) Happy path: geocode + one call => consolidated payload.
$threw = false;
try {
    $meta = $weather->fetchByCity('Nairobi');
} catch (Throwable $e) {
    $threw = true;
    echo '  unexpected exception: ' . $e->getMessage() . "\n";
}
check(!$threw, 'fetchByCity("Nairobi") returns without throwing');
if (!$threw) {
    check($meta['name'] === 'Nairobi', 'fetchByCity returns geocoded name');
    check(is_array($meta['current']) && isset($meta['current']['temp']), 'fetchByCity returns current weather');
    check($meta['timezone_offset'] === 10800, 'fetchByCity returns timezone offset');
    check(is_array($meta['daily']) && count($meta['daily']) === 8, 'fetchByCity returns 8 daily slots');
    check(isset($meta['daily'][1]['temp']['min'], $meta['daily'][1]['temp']['max']), 'daily slots carry min/max temps');
    check(is_array($meta['hourly']) && count($meta['hourly']) === 24, 'fetchByCity returns hourly slots');
    check(is_array($meta['alerts']) && count($meta['alerts']) === 1, 'fetchByCity returns alerts');
    check($meta['alerts'][0]['event'] === 'Heavy Rain Warning', 'alert carries event name');
}

// 3) City not found (404) maps to a user-safe exception.
$cityNotFound = false;
try {
    $weather->fetchByCity('NotFoundCity');
} catch (UserFacingException $e) {
    $cityNotFound = str_contains($e->getMessage(), 'City not found');
}
check($cityNotFound, 'fetchByCity("NotFoundCity") throws user-safe "City not found"');

// 4) Rejected key (401) maps to a user-safe exception.
$keyRejected = false;
try {
    $weather->fetchByCity('BadKey');
} catch (UserFacingException $e) {
    $keyRejected = str_contains($e->getMessage(), 'rejected');
}
check($keyRejected, 'fetchByCity("BadKey") throws user-safe "key rejected"');

// 4b) Provider failures map to a user-safe UpstreamException (-> 502), not a
//     bare RuntimeException (-> generic 500) or a client-blaming 4xx, and
//     never echo the request URL / API key.
$upstreamCases = [
    'UpstreamDown' => [$weather, 'UpstreamDown', 'provider 503 with JSON body'],
    'HtmlError'    => [$weather, 'HtmlError', 'provider 502 with non-JSON body'],
    'unreachable'  => [new Weather('203.0.113.9', 'TEST_KEY', 'http://127.0.0.1:1', 'metric'), 'Nairobi', 'unreachable provider'],
];
foreach ($upstreamCases as [$w, $city, $label]) {
    $caught = null;
    try {
        $w->fetchByCity($city);
    } catch (Throwable $e) {
        $caught = $e;
    }
    check($caught instanceof UpstreamException, "$label throws UpstreamException");
    check(
        $caught !== null && str_contains($caught->getMessage(), 'temporarily unavailable')
            && !str_contains($caught->getMessage(), 'TEST_KEY'),
        "$label message is user-safe"
    );
}
$unreachableCoords = null;
try {
    (new Weather('203.0.113.9', 'TEST_KEY', 'http://127.0.0.1:1', 'metric'))->fetchByCoords(1.0, 2.0);
} catch (Throwable $e) {
    $unreachableCoords = $e;
}
check($unreachableCoords instanceof UpstreamException, 'fetchByCoords against an unreachable provider throws UpstreamException');

// 4c) Transport and decode failures log the stage and diagnostic, not the search.
$logFile = tempnam(sys_get_temp_dir(), 'weatherapp_log_');
$prevLog = ini_set('error_log', $logFile);
$offline = new Weather('203.0.113.9', 'TEST_KEY', 'http://127.0.0.1:1', 'metric');
foreach ([[$offline, 'PrivateTown'], [$weather, 'HtmlError']] as [$w, $city]) {
    try {
        $w->fetchByCity($city);
    } catch (UpstreamException $e) {
        // Expected; only the log output matters here.
    }
}
ini_set('error_log', $prevLog === false ? '' : $prevLog);
$logged = (string)file_get_contents($logFile);
@unlink($logFile);
check(substr_count($logged, 'Geocode API request failed: ') === 2, 'request failures are logged with their stage');
check(
    !str_contains($logged, 'city=') && !str_contains($logged, 'PrivateTown') && !str_contains($logged, 'HtmlError'),
    'request failure log entries omit the searched city'
);

// 5) Geolocation: fetchByCoords reverse-geocodes a label and returns weather.
$threw2 = false;
try {
    $meta2 = $weather->fetchByCoords(-1.2868, 36.8172);
} catch (Throwable $e) {
    $threw2 = true;
    echo '  unexpected exception: ' . $e->getMessage() . "\n";
}
check(!$threw2, 'fetchByCoords returns without throwing');
if (!$threw2) {
    check($meta2['name'] === 'Your location', 'fetchByCoords reverse-geocodes a label');
    check(is_array($meta2['daily']) && count($meta2['daily']) === 8, 'fetchByCoords returns 8 daily slots');
}

// 5b) Coordinate lookup 404 maps to a location-appropriate message (not "City not found").
$coordNotFound = false;
$coordMsg = '';
try {
    $weather->fetchByCoords(0.0, 0.0);
} catch (UserFacingException $e) {
    $coordMsg = $e->getMessage();
    $coordNotFound = str_contains($coordMsg, 'location') && !str_contains($coordMsg, 'City not found');
}
check($coordNotFound, 'fetchByCoords 404 throws a location-appropriate message (not "City not found")');

// 6) Hourly + Alerts rendering (pure functions, no network needed).
$hourlyHtml = Hourly::displayHourly($meta['hourly'] ?? [], 10800, '°C');
check(str_contains($hourlyHtml, 'Hourly Forecast'), 'Hourly::displayHourly renders a heading');
check(str_contains($hourlyHtml, '°C'), 'Hourly::displayHourly renders temps in the requested unit');
check(Hourly::displayHourly([], 0, '°C') === '', 'Hourly::displayHourly returns empty string for no data');

$alertsHtml = Alerts::displayAlerts($meta['alerts'] ?? [], 10800);
check(str_contains($alertsHtml, 'Heavy Rain Warning'), 'Alerts::displayAlerts renders the event name');
check(str_contains($alertsHtml, 'Kenya Meteorological Department'), 'Alerts::displayAlerts renders the sender');
check(Alerts::displayAlerts([], 0) === '', 'Alerts::displayAlerts returns empty string for no alerts');

proc_terminate($proc);
proc_close($proc);

echo "\n" . ($failures === 0 ? "ALL ONE-CALL TESTS PASSED\n" : "$failures FAILURE(S)\n");
exit($failures === 0 ? 0 : 1);
