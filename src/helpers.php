<?php

declare(strict_types=1);

use SystemsX\Bridge\Bridge;
use SystemsX\Bridge\Http\HttpTransport;
use SystemsX\Bridge\Http\Transport;

if (! function_exists('bridge')) {
    /**
     * The Bridge client.
     *
     * Called with no argument it uses the configured key, which is what almost
     * every caller wants. Pass one to talk to Bridge as a different tenant.
     *
     * Note that `bridge(env('BRIDGE_API_KEY'))` is a trap rather than a shortcut:
     * env() returns null once config:cache has run, so it works locally and
     * authenticates as nobody in production. The configured key is read through
     * config(), which survives caching.
     */
    function bridge(?string $apiKey = null): Bridge
    {
        if ($apiKey === null) {
            return app(Bridge::class);
        }

        return new Bridge(
            transport: new HttpTransport(
                baseUrl: (string) config('bridge.url'),
                apiKey: $apiKey,
                timeout: (int) config('bridge.timeout.default', 30),
            ),
            pollInterval: (int) config('bridge.poll.interval', 2),
            pollTimeout: (int) config('bridge.poll.timeout', 300),
            stepsTimeout: (int) config('bridge.timeout.steps', 180),
            scrapeTimeout: (int) config('bridge.timeout.scrape', 90),
        );
    }
}

if (! function_exists('bridge_transport')) {
    /**
     * The transport the default client uses. For a test that wants to swap it.
     */
    function bridge_transport(): Transport
    {
        return app(Transport::class);
    }
}
