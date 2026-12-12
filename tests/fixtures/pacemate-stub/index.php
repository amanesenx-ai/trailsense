<?php
// Test double of the PaceMate partner API (tests/Http/PaceMateTrailRunsTest.php). Not deployed: tests/ is blocked by .htaccess.
// Mode file: ok | error | slow | garbage. Answers like PaceMate api.php?route=/partner/v1/trail-runs&trail_id=N.
$mode = trim((string) @file_get_contents(sys_get_temp_dir() . '/ts-pacemate-stub-mode')) ?: 'ok';
header('Content-Type: application/json');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth !== 'Bearer stub-key-0123456789') {
    http_response_code(401);
    exit('{"error":{"status":401,"message":"Missing or invalid API key."}}');
}
if (($_GET['route'] ?? '') !== '/partner/v1/trail-runs') {
    http_response_code(404);
    exit('{"error":{"status":404,"message":"Unknown endpoint."}}');
}
match ($mode) {
    'error' => (function () { http_response_code(503); echo '{"error":{"status":503,"message":"down"}}'; })(),
    'slow' => (function () { sleep(6); echo '{"data":[]}'; })(),
    'garbage' => print('<b>Fatal error</b>: something broke'),
    default => (function () {
        $j = json_decode((string) file_get_contents(__DIR__ . '/../pacemate-trail-runs.json'), true);
        $trail = (int) ($_GET['trail_id'] ?? 0);
        $j['data'] = array_values(array_filter($j['data'], fn ($r) => $r['trail']['id'] === $trail));
        $j['count'] = count($j['data']);
        echo json_encode($j);
    })(),
};
