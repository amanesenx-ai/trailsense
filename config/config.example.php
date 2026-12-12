<?php
// Copy to config/config.php and fill in. config.php is git-ignored (secrets never committed).
return [
    'db' => [
        'dsn'      => 'pgsql:host=localhost;port=5432;dbname=trailsense',
        'user'     => 'YOUR_USER',
        'password' => 'YOUR_PASSWORD',
        'schema'   => 'public',
    ],
    'db_test' => null,                   // tests only, e.g. same shape as 'db' pointing to trailsense_test
    'base_url'         => '/',
    'weather_provider' => 'open-meteo',  // 'open-meteo' in production; 'demo' only for offline local demos (ADR-004)
    'debug'            => false,
    'timezone'         => 'Europe/Lisbon',
    // Release 7 — integration with PaceMate (docs/INTEGRATION.md). Leave empty to switch the integration off.
    // PaceMate partner API (TrailSense reads club trail runs from it). Env PACEMATE_API_URL / PACEMATE_API_KEY win.
    'pacemate' => [
        'api_url' => '',                 // e.g. 'https://datc.alwaysdata.net/api.php'
        'api_key' => '',                 // the key PaceMate gave TrailSense (PaceMate: PARTNER_KEY_TRAILSENSE)
    ],
    // Keys partner apps use to WRITE to the TrailSense API (POST /api/v1/trails/{id}/reports). Min 16 chars.
    // Env PARTNER_KEY_PACEMATE wins. Generate with: php -r "echo bin2hex(random_bytes(24));"
    'partner_keys' => [
        'pacemate' => '',
    ],
];
