<?php
declare(strict_types=1);

namespace TrailSense\Api;

/**
 * Release 7 (integration with PaceMate): who is calling a partner (write) endpoint.
 * Each partner app has its own secret key, sent as "Authorization: Bearer <key>" (or "X-API-Key: <key>").
 * Keys live in config/config.php 'partner_keys' => ['pacemate' => '...'] or in the env var PARTNER_KEY_PACEMATE.
 * Read endpoints stay public (ADR-013); only writes need a key (ADR-023).
 */
final class PartnerAuth
{
    /** @return array<string,string> partner name => key (empty keys are ignored) */
    public static function keys(): array
    {
        $keys = [];
        foreach ((array) (config('partner_keys') ?? []) as $name => $key) {
            $keys[(string) $name] = (string) $key;
        }
        foreach (\TrailSense\Repositories\TrailReportRepository::PARTNER_SOURCES as $name) {
            $env = getenv('PARTNER_KEY_' . strtoupper($name));
            if ($env !== false && $env !== '') {
                $keys[$name] = $env;
            }
        }
        return array_filter($keys, fn (string $k) => strlen($k) >= 16);
    }

    /** The key sent with the request, or '' if none. */
    public static function keyFrom(array $server): string
    {
        $auth = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m)) {
            return $m[1];
        }
        return trim((string) ($server['HTTP_X_API_KEY'] ?? ''));
    }

    /**
     * @return string the partner's name
     * @throws ApiError 401 no key, 403 unknown key
     */
    public static function require(array $server, ?array $keys = null): string
    {
        $sent = self::keyFrom($server);
        if ($sent === '') {
            throw new ApiError(401, 'Missing API key. Send "Authorization: Bearer <key>".');
        }
        foreach ($keys ?? self::keys() as $name => $key) {
            if (hash_equals($key, $sent)) {
                return $name;
            }
        }
        throw new ApiError(403, 'This API key is not valid.');
    }
}
