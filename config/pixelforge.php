<?php

return [
    // Base URL of the Pixelforge API (includes the /v1 prefix).
    'base_url' => env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'),

    // API key for the current environment. Each environment uses its own key so that
    // GET /v1/usage and webhook deliveries are scoped per-environment.
    'api_key' => env('PIXELFORGE_API_KEY'),

    // Signing secret (whsec_...) for the webhook endpoint tied to this environment's key.
    'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),

    // Markup applied on top of Pixelforge's cost. 0.25 => users pay cost * 1.25.
    'markup' => env('PIXELFORGE_MARKUP', '0.25'),

    // Free credit (USD) granted to a user on signup so they can try a generation immediately.
    'signup_grant' => env('PIXELFORGE_SIGNUP_GRANT', '5.00'),

    // Reject webhook signatures whose timestamp is older than this many seconds (replay guard).
    // event_id de-duplication is the primary defence; this only hardens against replay.
    'webhook_tolerance' => (int) env('PIXELFORGE_WEBHOOK_TOLERANCE', 300),

    // HTTP timeouts (seconds) for outbound calls to Pixelforge.
    'timeout' => (int) env('PIXELFORGE_TIMEOUT', 20),

    // How long before a generation's image URL expires we consider it stale (display only).
    'image_ttl_hours' => 24,
];
