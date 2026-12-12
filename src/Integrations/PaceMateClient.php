<?php
declare(strict_types=1);

namespace TrailSense\Integrations;

/**
 * Release 7 (Assignment 3): TrailSense consumes the PaceMate partner API to show club trail runs on a trail page.
 * GET {api_url}?route=/partner/v1/trail-runs&trail_id={id}  with "Authorization: Bearer <key>".
 *
 * Resilience rules (docs/INTEGRATION.md):
 *  - short timeouts (connect 2 s, total 4 s): a slow PaceMate never blocks the trail page for long;
 *  - answers are cached 5 minutes; if PaceMate fails, the last good answer (up to 24 h) is shown, marked as stale;
 *  - every item is checked against the contract; items that do not match are dropped (never shown half-broken);
 *  - any failure becomes status "unavailable" with a friendly message, never an exception for the page.
 */
final class PaceMateClient
{
    private const FRESH = 300;
    private const STALE = 86400;

    /** @var callable(string,array,int):?array{0:int,1:string} */
    private $fetch;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
        ?callable $fetch = null,
        private readonly ?string $cacheDir = null,
        private readonly int $timeout = 4,
    ) {
        $this->fetch = $fetch ?? [self::class, 'httpGet'];
    }

    /** Built from config/config.php 'pacemate' => [...] ; env PACEMATE_API_URL / PACEMATE_API_KEY win. */
    public static function fromConfig(): self
    {
        $cfg = (array) (config('pacemate') ?? []);
        $url = getenv('PACEMATE_API_URL') ?: (string) ($cfg['api_url'] ?? '');
        $key = getenv('PACEMATE_API_KEY') ?: (string) ($cfg['api_key'] ?? '');
        return new self($url, $key, null, TS_ROOT . '/var/cache');
    }

    public function enabled(): bool
    {
        return $this->apiUrl !== '' && $this->apiKey !== '';
    }

    /**
     * Upcoming PaceMate trail runs on one TrailSense trail.
     * @return array{status:string,runs:list<array>,message:string,stale:bool,dropped:int}
     */
    public function trailRuns(int $trailId, int $limit = 5): array
    {
        if (!$this->enabled()) {
            return self::result('disabled', [], 'Club trail runs from PaceMate are not configured on this server.');
        }
        $cacheFile = $this->cacheDir ? $this->cacheDir . '/pacemate-runs-' . md5($this->apiUrl) . '-' . $trailId . '.json' : null;
        $cached = $cacheFile && is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && ($cached['saved'] ?? 0) > time() - self::FRESH) {
            return self::result('ok', array_slice($cached['runs'], 0, $limit), '', false, (int) ($cached['dropped'] ?? 0));
        }

        $url = $this->apiUrl . (str_contains($this->apiUrl, '?') ? '&' : '?')
            . http_build_query(['route' => '/partner/v1/trail-runs', 'trail_id' => $trailId, 'limit' => $limit]);
        $answer = ($this->fetch)($url, ['Authorization: Bearer ' . $this->apiKey, 'X-API-Key: ' . $this->apiKey,
            'Accept: application/json', 'User-Agent: TrailSense/1 (+partner integration)'], $this->timeout);
        $parsed = $answer === null ? null : self::parse($answer[0], $answer[1]);

        if ($parsed === null) {
            if (is_array($cached) && ($cached['saved'] ?? 0) > time() - self::STALE) {
                return self::result('ok', array_slice($cached['runs'], 0, $limit), 'PaceMate is not answering; showing runs from earlier.', true,
                    (int) ($cached['dropped'] ?? 0));
            }
            $why = $answer === null ? 'did not answer in time' : 'answered with an error (' . $answer[0] . ')';
            error_log("[TrailSense] PaceMate $why for trail $trailId");
            return self::result('unavailable', [], 'Club trail runs from PaceMate are not available right now.');
        }
        [$runs, $dropped] = $parsed;
        if ($cacheFile) {
            @mkdir(dirname($cacheFile), 0775, true);
            @file_put_contents($cacheFile, json_encode(['saved' => time(), 'runs' => $runs, 'dropped' => $dropped]), LOCK_EX);
        }
        return self::result('ok', array_slice($runs, 0, $limit), '', false, $dropped);
    }

    /**
     * Contract check of the PaceMate answer. Returns null if the answer as a whole is unusable.
     * @return array{0:list<array>,1:int}|null [valid runs, number of items dropped]
     */
    public static function parse(int $status, string $body): ?array
    {
        if ($status !== 200) {
            return null;
        }
        $json = json_decode($body, true);
        if (!is_array($json) || !isset($json['data']) || !is_array($json['data']) || !array_is_list($json['data'])) {
            return null;
        }
        $runs = [];
        $dropped = 0;
        foreach ($json['data'] as $item) {
            $run = self::run($item);
            $run === null ? $dropped++ : $runs[] = $run;
        }
        usort($runs, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));
        return [$runs, $dropped];
    }

    /** One run in the shape the view needs, or null if the item breaks the contract. */
    private static function run(mixed $i): ?array
    {
        if (!is_array($i) || !is_int($i['id'] ?? null) || !is_string($i['title'] ?? null) || trim($i['title']) === ''
            || !is_string($i['starts_at'] ?? null) || !is_numeric($i['distance_km'] ?? null)
            || !is_int($i['spots_left'] ?? null) || !is_int($i['capacity'] ?? null)
            || !is_string($i['link'] ?? null) || !preg_match('#^https?://#', $i['link'])) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($i['starts_at']);
        } catch (\Throwable) {
            return null;
        }
        $tz = new \DateTimeZone(date_default_timezone_get());
        return [
            'id' => $i['id'], 'title' => mb_substr(trim($i['title']), 0, 150),
            'club' => is_string($i['club']['name'] ?? null) ? mb_substr($i['club']['name'], 0, 120) : 'PaceMate club',
            'starts_at' => $at->setTimezone($tz)->format(DATE_ATOM),
            'date_label' => $at->setTimezone($tz)->format('D j M · H:i'),
            'distance_km' => (float) $i['distance_km'],
            'pace' => is_string($i['pace']['label'] ?? null) ? $i['pace']['label'] : '',
            'level' => is_string($i['level'] ?? null) ? $i['level'] : '',
            'meeting_point' => is_string($i['meeting_point'] ?? null) ? $i['meeting_point'] : '',
            'capacity' => $i['capacity'], 'spots_left' => max(0, $i['spots_left']),
            'link' => $i['link'],
        ];
    }

    private static function result(string $status, array $runs, string $message, bool $stale = false, int $dropped = 0): array
    {
        return ['status' => $status, 'runs' => $runs, 'message' => $message, 'stale' => $stale, 'dropped' => $dropped];
    }

    /** @return array{0:int,1:string}|null status and body, or null on network error / timeout */
    public static function httpGet(string $url, array $headers, int $timeout): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(2, $timeout), CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $body === false ? null : [$status, (string) $body];
    }
}
