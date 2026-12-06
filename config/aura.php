<?php

return [
    'app_key' => env('AURA_APP_KEY', ''),
    'legacy_app_key' => env('AURA_LEGACY_APP_KEY', ''),
    'policy_version' => env('AURA_POLICY_VERSION', '2026-12-04'),
    'min_age' => (int) env('AURA_MIN_AGE', 13),
    'alerts_email' => env('AURA_ALERTS_EMAIL', 'soporte@aurasupport.net'),

    // Recompensas de desafios calculadas 100% en servidor (nunca confiar en el cliente)
    'challenge_rewards' => [
        'facil' => 10,
        'fácil' => 10,
        'media' => 20,
        'medio' => 20,
        'dificil' => 35,
        'difícil' => 35,
        'experto' => 50,
    ],

    'iap' => [
        'google_package_name' => env('GOOGLE_PLAY_PACKAGE_NAME', 'com.aura.app'),
        'google_service_account_json' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON', ''),
        'apple_bundle_id' => env('APPLE_BUNDLE_ID', 'com.aura.app'),
        'apple_shared_secret' => env('APPLE_SHARED_SECRET', ''),
    ],
];
