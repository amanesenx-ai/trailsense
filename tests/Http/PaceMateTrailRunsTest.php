<?php
declare(strict_types=1);

/**
 * Release 7 (Assignment 3): the trail page shows club trail runs read from the PaceMate partner API.
 * PaceMate is replaced by a stub server (tests/fixtures/pacemate-stub) so we can make it fail on purpose:
 * HTTP error, timeout (slow), garbage. The trail page must always load.
 */
$port = 8192;
$stubPort = 8193;
$server = null;
$stub = null;
$base = "http://127.0.0.1:$port";
$modeFile = sys_get_temp_dir() . '/ts-pacemate-stub-mode';
$clearCache = fn () => @array_map('unlink', glob(TS_ROOT . '/var/cache/pacemate-runs-*.json') ?: []);
$page = function (int $trail) use ($base): Browser {
    $b = new Browser($base);
    $b->get('r=login')->post('r=login.submit', ['email' => 'joana@trailsense.pt', 'password' => 'trailsense123']);
    return $b->get("r=trail&id=$trail");
};

return [
    '__before' => function () use (&$server, &$stub, $port, $stubPort, $modeFile, $clearCache) {
        resetTestDatabase();
        $clearCache();
        file_put_contents($modeFile, 'ok');
        $stub = proc_open(sprintf('exec php -S 127.0.0.1:%d -t %s', $stubPort, escapeshellarg(__DIR__ . '/../fixtures/pacemate-stub')),
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $p1);
        $cmd = sprintf('TS_ENV=test PACEMATE_API_URL=%s PACEMATE_API_KEY=stub-key-0123456789 exec php -S 127.0.0.1:%d -t %s',
            escapeshellarg("http://127.0.0.1:$stubPort/index.php"), $port, escapeshellarg(TS_ROOT . '/public'));
        $server = proc_open($cmd, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $p2);
        for ($i = 0; $i < 50 && !(@fsockopen('127.0.0.1', $port) && @fsockopen('127.0.0.1', $stubPort)); $i++) { usleep(100000); }
    },
    '__after' => function () use (&$server, &$stub, $modeFile, $clearCache) {
        foreach ([$server, $stub] as $p) { if ($p) { proc_terminate($p); } }
        @unlink($modeFile);
        $clearCache();
    },

    'trail page lists the PaceMate club runs on that trail, with places and a link to PaceMate' => function () use ($page) {
        $b = $page(3);
        assertSame(200, $b->status);
        foreach (['Club trail runs here · PaceMate', 'Trail Run: Serras do Porto (Castelo loop)', 'Porto Running Community',
            '11 places left', 'index.php?run=20', 'View on PaceMate', 'pace 6:30–7:30 min/km'] as $n) {
            assertContains($n, $b->body);
        }
        assertNotContains('Roman Mines Hill Repeats', $b->body, 'runs of other trails are not shown');
    },
    'each club run has a high-contrast PaceMate button that opens the partner app (AC15.2)' => function () use ($page) {
        $b = $page(3);
        assertContains('class="btn btn-pacemate', $b->body);
        assertContains('target="_blank" rel="noopener"', $b->body);
        assertContains('(opens PaceMate)', $b->body);
    },
    'a trail without club runs says so (empty state)' => function () use ($page) {
        $b = $page(7);
        assertSame(200, $b->status);
        assertContains('No running club has planned a run on this trail yet', $b->body);
    },
    'PaceMate answers 503 → trail page still loads, with a clear message' => function () use ($page, $modeFile, $clearCache) {
        $clearCache();
        file_put_contents($modeFile, 'error');
        $b = $page(2);
        assertSame(200, $b->status);
        assertContains('PaceMate is not answering right now', $b->body);
        assertContains('Trilho dos Romanos', $b->body, 'rest of the page is there');
    },
    'PaceMate answers garbage → same graceful message' => function () use ($page, $modeFile, $clearCache) {
        $clearCache();
        file_put_contents($modeFile, 'garbage');
        $b = $page(2);
        assertSame(200, $b->status);
        assertContains('PaceMate is not answering right now', $b->body);
    },
    'PaceMate too slow → the page gives up after the timeout (≈4 s), not after 6 s' => function () use ($page, $modeFile, $clearCache) {
        $clearCache();
        file_put_contents($modeFile, 'slow');
        $t = microtime(true);
        $b = $page(2);
        $took = microtime(true) - $t;
        assertSame(200, $b->status);
        assertContains('PaceMate is not answering right now', $b->body);
        assertTrue($took < 5.8, sprintf('took %.1fs', $took));
    },
    'PaceMate goes down after a good answer → last runs shown, marked as earlier data' => function () use ($page, $modeFile, $clearCache) {
        $clearCache();
        file_put_contents($modeFile, 'ok');
        $page(3);
        foreach (glob(TS_ROOT . '/var/cache/pacemate-runs-*.json') as $f) {
            $j = json_decode((string) file_get_contents($f), true);
            $j['saved'] = time() - 900;
            file_put_contents($f, json_encode($j));
        }
        file_put_contents($modeFile, 'error');
        $b = $page(3);
        assertContains('Castelo loop', $b->body);
        assertContains('showing runs from earlier', $b->body);
    },
];
