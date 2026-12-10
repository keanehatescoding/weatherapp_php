<?php
declare(strict_types=1);

/**
 * Issues a CSRF token (JSON) for the current session.
 * sanitize.js fetches this on load and refreshes the token before submitting;
 * index.php embeds one server-side for the no-JavaScript form.
 */
require_once __DIR__ . '/app/Weather.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
http_response_code(200);
echo json_encode(['token' => Weather::csrfToken()]);
