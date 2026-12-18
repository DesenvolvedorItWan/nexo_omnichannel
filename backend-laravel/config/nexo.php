<?php

return [
    'dialogflow' => json_decode(env('NEXO_DIALOGFLOW_FILES', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'realtime' => env('NEXO_REALTIME', false),
    'ws' => env('NEXO_WS_URL', 'ws://127.0.0.1:8185'),
    'origin' => rtrim(env('NEXO_PUBLIC_URL', ''), '/'),
    'app' => env('NEXO_META_APP_ID'),
    'signup' => env('NEXO_META_CONFIG_ID'),
    'secret' => env('NEXO_META_APP_SECRET'),
    'verify' => env('NEXO_META_VERIFY_TOKEN'),
    'credentials' => json_decode(env('NEXO_CONNECTOR_SECRETS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'campaigns' => env('NEXO_ALLOW_CAMPAIGNS', false),
    'dispatch' => env('NEXO_ALLOW_DISPATCH',false),
];
