<?php
declare(strict_types=1);

/**
 * Release 7 (Assignment 3): TrailSense ⇄ PaceMate integration — the parts that need no network.
 * Contract of the PaceMate partner API (fixture recorded from a real PaceMate answer), failure modes
 * (timeout, 5xx, broken JSON, wrong shape), cache and stale fallback, and partner authentication.
 */

use TrailSense\Api\ApiError;
use TrailSense\Api\PartnerAuth;
use TrailSense\Api\ReportInput;
use TrailSense\Integrations\PaceMateClient;

$fixture = (string) file_get_contents(__DIR__ . '/../fixtures/pacemate-trail-runs.json');
$tmp = function (): string {
    $d = sys_get_temp_dir() . '/ts-pm-cache-' . bin2hex(random_bytes(4));
    mkdir($d);
    return $d;
};

return [
    'contract: the recorded PaceMate answer is accepted, runs sorted by start time' => function () use ($fixture) {
        [$runs, $dropped] = PaceMateClient::parse(200, $fixture);
        assertSame(0, $dropped);
        assertSame(3, count($runs));
        assertSame('Trail Run: Serras do Porto (Castelo loop)', $runs[0]['title']);
        assertSame('Porto Running Community', $runs[0]['club']);
        assertSame('6:30–7:30', $runs[0]['pace']);
        assertSame(11, $runs[0]['spots_left']);
        assertTrue(str_starts_with($runs[0]['link'], 'http'));
        // PaceMate may send them in any order: TrailSense shows the earliest first
        $j = json_decode($fixture, true);
        $j['data'] = array_reverse($j['data']);
        [$again] = PaceMateClient::parse(200, json_encode($j));
        assertSame(array_column($runs, 'id'), array_column($again, 'id'));
    },
    'contract: items that break the contract are dropped, the rest is kept' => function () use ($fixture) {
        $j = json_decode($fixture, true);
        $j['data'][] = ['id' => '15', 'title' => 'id as string'];                    // wrong type
        $j['data'][] = ['id' => 16, 'title' => 'x', 'starts_at' => 'not a date', 'distance_km' => 5,
            'spots_left' => 1, 'capacity' => 2, 'link' => 'http://x'];               // bad date
        $j['data'][] = ['id' => 17, 'title' => 'js link', 'starts_at' => '2026-12-20T09:00:00Z', 'distance_km' => 5,
            'spots_left' => 1, 'capacity' => 2, 'link' => 'javascript:alert(1)'];      // unsafe link
        [$runs, $dropped] = PaceMateClient::parse(200, json_encode($j));
        assertSame(3, count($runs));
        assertSame(3, $dropped);
    },
    'contract: wrong status, broken JSON or missing data list → unusable answer' => function () {
        assertSame(null, PaceMateClient::parse(500, '{"data":[]}'));
        assertSame(null, PaceMateClient::parse(200, '<html>Fatal error</html>'));
        assertSame(null, PaceMateClient::parse(200, '{"items":[]}'));
        assertSame(null, PaceMateClient::parse(200, '{"data":{"id":1}}'));
        assertSame([[], 0], PaceMateClient::parse(200, '{"data":[]}'), 'empty list is valid');
    },
    'client sends the key as a Bearer token and asks for the right trail' => function () use ($fixture) {
        $seen = [];
        $c = new PaceMateClient('https://pm.example/api.php', 'k-1234567890abcdef', function ($url, $headers) use (&$seen, $fixture) {
            $seen = [$url, $headers];
            return [200, $fixture];
        });
        $r = $c->trailRuns(3);
        assertSame('ok', $r['status']);
        assertContains('route=%2Fpartner%2Fv1%2Ftrail-runs', $seen[0]);
        assertContains('trail_id=3', $seen[0]);
        assertTrue(in_array('Authorization: Bearer k-1234567890abcdef', $seen[1], true));
    },
    'PaceMate down (timeout) → status unavailable, no exception' => function () {
        $c = new PaceMateClient('https://pm.example/api.php', 'k-1234567890abcdef', fn () => null);
        $r = $c->trailRuns(3);
        assertSame('unavailable', $r['status']);
        assertSame([], $r['runs']);
    },
    'PaceMate rejects our key (401/403) → unavailable, not a crash' => function () {
        $c = new PaceMateClient('https://pm.example/api.php', 'wrong-key-12345678', fn () => [403, '{"error":{"status":403}}']);
        assertSame('unavailable', $c->trailRuns(3)['status']);
    },
    'answers are cached; when PaceMate fails later the last good answer is shown as stale' => function () use ($fixture, $tmp) {
        $dir = $tmp();
        $calls = 0;
        $up = true;
        $fetch = function () use (&$calls, &$up, $fixture) { $calls++; return $up ? [200, $fixture] : null; };
        $c = new PaceMateClient('https://pm.example/api.php', 'k-1234567890abcdef', $fetch, $dir);
        assertSame(3, count($c->trailRuns(3)['runs']));
        $c->trailRuns(3);
        assertSame(1, $calls, 'second call served from cache');
        // make the cache old (10 min) and take PaceMate down
        $file = glob("$dir/pacemate-runs-*.json")[0];
        $j = json_decode((string) file_get_contents($file), true);
        $j['saved'] = time() - 600;
        file_put_contents($file, json_encode($j));
        $up = false;
        $r = $c->trailRuns(3);
        assertSame(2, $calls);
        assertSame('ok', $r['status']);
        assertTrue($r['stale'], 'marked as stale');
        assertSame(3, count($r['runs']));
    },
    'integration switched off when url or key is missing' => function () {
        assertSame('disabled', (new PaceMateClient('', 'k-1234567890abcdef', fn () => [200, '{}']))->trailRuns(1)['status']);
        assertSame('disabled', (new PaceMateClient('https://pm.example/api.php', '', fn () => [200, '{}']))->trailRuns(1)['status']);
    },
    'partner auth: no key → 401, unknown key → 403, right key → partner name' => function () {
        $keys = ['pacemate' => 'secret-key-0123456789'];
        assertSame(401, assertThrows(fn () => PartnerAuth::require([], $keys), ApiError::class)->status);
        assertSame(403, assertThrows(fn () => PartnerAuth::require(['HTTP_AUTHORIZATION' => 'Bearer nope'], $keys), ApiError::class)->status);
        assertSame('pacemate', PartnerAuth::require(['HTTP_AUTHORIZATION' => 'Bearer secret-key-0123456789'], $keys));
        assertSame('pacemate', PartnerAuth::require(['HTTP_X_API_KEY' => 'secret-key-0123456789'], $keys), 'X-API-Key fallback');
    },
    'report input: valid report is cleaned; each bad field gets its own message (422)' => function () {
        $ok = ReportInput::validate(['condition' => 'muddy', 'note' => '  slippery  ', 'reporter_name' => 'Ana S.', 'external_id' => 'pacemate-a12-u3']);
        assertSame('slippery', $ok['note']);
        $e = assertThrows(fn () => ReportInput::validate(['condition' => 'flooded', 'note' => str_repeat('x', 301),
            'reporter_name' => '', 'external_id' => 'has spaces']), ApiError::class);
        assertSame(422, $e->status);
        assertSame(['condition', 'note', 'reporter_name', 'external_id'], array_keys($e->fields));
    },
];
