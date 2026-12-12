<?php
declare(strict_types=1);

/**
 * Release 7 (Assignment 3): POST /api/v1/trails/{id}/reports — PaceMate sends trail reports to TrailSense.
 * Real HTTP to php -S on the test database. Covers authentication between systems, errors, idempotency,
 * the effect on the risk check, and regressions of the read-only API.
 */
$port = 8191;
$server = null;
$base = "http://127.0.0.1:$port";
$key = 'test-partner-key-0123456789';
$call = function (string $method, string $path, ?string $body = null, array $headers = []) use ($base): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string) curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, json_decode(substr($raw, $hs), true), substr($raw, 0, $hs)];
};
$report = fn (array $over = []) => json_encode($over + ['condition' => 'muddy', 'note' => 'Slippery descent after km 3.',
    'reporter_name' => 'Ana S. · Porto Running Community', 'external_id' => 'pacemate-a13-u1']);
$json = fn (string $k) => ['Content-Type: application/json', "Authorization: Bearer $k"];
$tomorrow = (new DateTimeImmutable('+1 day'))->format('Y-m-d');

return [
    '__before' => function () use (&$server, $port, $key) {
        resetTestDatabase();
        $cmd = sprintf('TS_ENV=test PARTNER_KEY_PACEMATE=%s exec php -S 127.0.0.1:%d -t %s', escapeshellarg($key), $port,
            escapeshellarg(TS_ROOT . '/public'));
        $server = proc_open($cmd, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
    },
    '__after' => function () use (&$server) { if ($server) { proc_terminate($server); } },

    'auth: no key → 401, wrong key → 403; nothing is stored' => function () use ($call, $report) {
        [$st, $j] = $call('POST', '/api/v1/trails/3/reports', $report(), ['Content-Type: application/json']);
        assertSame(401, $st);
        assertContains('API key', $j['error']['message']);
        [$st] = $call('POST', '/api/v1/trails/3/reports', $report(), ['Content-Type: application/json', 'Authorization: Bearer guess-guess-guess-guess']);
        assertSame(403, $st);
        $n = (int) \TrailSense\Core\Database::connection()->query("SELECT COUNT(*) FROM trail_report WHERE external_id = 'pacemate-a13-u1'")->fetchColumn();
        assertSame(0, $n);
    },
    'errors: unknown trail 404, not JSON 415, broken JSON 400, invalid fields 422 with per-field messages' => function () use ($call, $report, $json, $key) {
        assertSame(404, $call('POST', '/api/v1/trails/999/reports', $report(), $json($key))[0]);
        assertSame(415, $call('POST', '/api/v1/trails/3/reports', 'condition=muddy', ['Content-Type: application/x-www-form-urlencoded', "Authorization: Bearer $key"])[0]);
        assertSame(400, $call('POST', '/api/v1/trails/3/reports', '{"condition":', $json($key))[0]);
        [$st, $j] = $call('POST', '/api/v1/trails/3/reports', $report(['condition' => 'flooded', 'external_id' => '']), $json($key));
        assertSame(422, $st);
        assertSame(['condition', 'external_id'], array_keys($j['error']['fields']));
    },
    'valid report → 201; the same external_id again → 200 replay, still one report (idempotent)' => function () use ($call, $report, $json, $key) {
        [$st, $j, $h] = $call('POST', '/api/v1/trails/3/reports', $report(), $json($key));
        assertSame(201, $st);
        assertSame('pacemate', $j['data']['source']);
        assertSame(false, $j['data']['replayed']);
        assertContains('X-API-Version: 1', $h);
        [$st2, $j2] = $call('POST', '/api/v1/trails/3/reports', $report(['note' => 'changed text is ignored']), $json($key));
        assertSame(200, $st2);
        assertSame(true, $j2['data']['replayed']);
        assertSame($j['data']['id'], $j2['data']['id']);
        assertSame('Slippery descent after km 3.', $j2['data']['note']);
        $n = (int) \TrailSense\Core\Database::connection()->query("SELECT COUNT(*) FROM trail_report WHERE external_id = 'pacemate-a13-u1'")->fetchColumn();
        assertSame(1, $n);
    },
    'same external_id on another trail → 409 (inconsistent data is refused)' => function () use ($call, $report, $json, $key) {
        assertSame(409, $call('POST', '/api/v1/trails/2/reports', $report(), $json($key))[0]);
    },
    'the partner report is visible to hikers: API trail detail and trail page' => function () use ($call, $base) {
        [$st, $j] = $call('GET', '/api/v1/trails/3');
        assertSame(200, $st);
        assertSame('pacemate', $j['data']['recent_reports'][0]['source']);
        $b = new Browser($base);
        $b->get('r=login')->post('r=login.submit', ['email' => 'joana@trailsense.pt', 'password' => 'trailsense123']);
        $b->get('r=trail&id=3');
        assertSame(200, $b->status);
        assertContains('Ana S. · Porto Running Community', $b->body);
        assertContains('via PaceMate', $b->body);
    },
    'a "closed" report from PaceMate changes the hikers\' risk check for that trail' => function () use ($call, $report, $json, $key, $tomorrow) {
        [, $before] = $call('GET', "/api/v1/trails/2/conditions?date=$tomorrow&start=10:00");
        [$st] = $call('POST', '/api/v1/trails/2/reports', $report(['condition' => 'closed', 'external_id' => 'pacemate-a20-u4',
            'note' => 'Path closed by the council after a landslide.']), $json($key));
        assertSame(201, $st);
        [, $after] = $call('GET', "/api/v1/trails/2/conditions?date=$tomorrow&start=10:00");
        assertTrue($before['data']['overall'] !== 'warning', 'not a warning before');
        assertSame('warning', $after['data']['overall']);
    },
    'regression: the rest of the API is still read-only and unchanged' => function () use ($call, $json, $key) {
        assertSame(405, $call('POST', '/api/v1/trails', '{}', $json($key))[0]);
        assertSame(405, $call('DELETE', '/api/v1/trails/3/reports', null, $json($key))[0]);
        [$st, $j] = $call('GET', '/api/v1');
        assertSame(200, $st);
        assertSame('v1', $j['version']);
        assertSame(204, $call('OPTIONS', '/api/v1/trails/3/reports')[0], 'CORS preflight');
    },
];
