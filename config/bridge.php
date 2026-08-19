<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Bridge instance
    |--------------------------------------------------------------------------
    |
    | The base URL of the Bridge deployment to talk to, without a trailing
    | slash and without the /external/v1 prefix — the SDK adds that itself.
    |
    */

    'url' => env('BRIDGE_URL'),

    /*
    |--------------------------------------------------------------------------
    | API key
    |--------------------------------------------------------------------------
    |
    | Minted in Bridge under Settings -> API keys. Shown once. Sent as a bearer
    | token. A caller that talks to Bridge as more than one tenant should pass
    | the key to bridge() explicitly instead of relying on this.
    |
    */

    'api_key' => env('BRIDGE_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Request timeouts (seconds)
    |--------------------------------------------------------------------------
    |
    | `default` covers everything except a batch of browser steps, which can
    | legitimately sit for a while: a single wait_for_element inside Bridge
    | defaults to 30s and a batch may hold several.
    |
    | `scrape` is for bridge()->scrape(), which blocks while Bridge takes a
    | browser and loads the page — there is no hash to poll, so the whole of the
    | work happens inside the one request.
    |
    */

    'timeout' => [
        'default' => (int) env('BRIDGE_TIMEOUT', 30),
        'steps' => (int) env('BRIDGE_STEPS_TIMEOUT', 180),
        'scrape' => (int) env('BRIDGE_SCRAPE_TIMEOUT', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Polling
    |--------------------------------------------------------------------------
    |
    | How PendingRun::wait() waits for a playbook to finish. Polling client-side
    | rather than using Bridge's wait_live keeps a Bridge worker free while we
    | wait; Bridge runs on Octane with a bounded worker count.
    |
    | `timeout` should stay at or above Bridge's own 300s run timeout, or wait()
    | gives up on runs that were going to succeed.
    |
    */

    'poll' => [
        'interval' => (int) env('BRIDGE_POLL_INTERVAL', 2),
        'timeout' => (int) env('BRIDGE_POLL_TIMEOUT', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Manifest verification
    |--------------------------------------------------------------------------
    |
    | When true the SDK fetches /external/v1/manifest before its first call and
    | refuses to run against a Bridge whose API version it does not know. Worth
    | enabling in CI; wasteful in production, where the version header on every
    | response already catches a mismatch.
    |
    */

    'verify_manifest' => (bool) env('BRIDGE_VERIFY_MANIFEST', false),

];
