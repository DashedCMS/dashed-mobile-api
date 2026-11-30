<?php

declare(strict_types=1);

return [
    // Advisory poll interval (seconds) returned to the mobile client.
    'poll_interval_seconds' => 5,

    // Default pagination size for list endpoints.
    'default_page_size' => 25,

    // Token lifetime in minutes (null = use Sanctum's default / non-expiring).
    'token_ttl' => null,

    // App-versie-eisen voor de mobiele app. Ops kan deze waarden ophogen om
    // gebruikers tot updaten te bewegen: 'latest' toont een (negeerbare) banner,
    // 'min_supported' (of 'force_update' = true) toont een blokkerende modal.
    'app_version' => [
        'min_supported' => '0.0.0',
        'latest' => '0.0.0',
        'force_update' => false,
        'message' => null,
    ],

    // EAS Update-webhook: EAS roept dit endpoint aan zodra een OTA gepubliceerd
    // is, waarna we alle toestellen een "nieuwe versie"-push sturen. De secret
    // moet gelijk zijn aan het secret dat bij `eas webhook:create` is ingesteld;
    // zonder secret doet het endpoint niets. 'branch' beperkt tot updates op die
    // branch (leeg = elke branch).
    'eas_webhook' => [
        'secret' => env('EAS_WEBHOOK_SECRET'),
        'branch' => env('EAS_WEBHOOK_BRANCH', 'production'),
    ],

    // APNs for iOS Live Activities (push-to-start, update, end). Without a key
    // id and a readable .p8 key file everything stays inert: tokens are still
    // stored, but no push goes out.
    'apns' => [
        'key_id' => env('DASHED_APNS_KEY_ID'),
        'team_id' => env('DASHED_APNS_TEAM_ID', '94WKTNHDJB'),
        'key_path' => env('DASHED_APNS_KEY_PATH'),
        'bundle_id' => env('DASHED_APNS_BUNDLE_ID', 'nl.dashed.app'),
    ],
];
