<?php

declare(strict_types=1);

namespace SystemsX\Bridge;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Http\HttpTransport;
use SystemsX\Bridge\Http\Transport;

final class BridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bridge.php', 'bridge');

        // Scoped rather than singleton. The consuming application may well run on
        // Octane too, and Bridge caches a manifest on the instance — a singleton
        // would carry one deployment's manifest across every later request in that
        // worker.
        $this->app->scoped(Transport::class, fn (): Transport => new HttpTransport(
            baseUrl: $this->requiredConfig('bridge.url', 'BRIDGE_URL'),
            apiKey: $this->requiredConfig('bridge.api_key', 'BRIDGE_API_KEY'),
            timeout: (int) $this->config()->get('bridge.timeout.default', 30),
        ));

        $this->app->scoped(Bridge::class, fn (): Bridge => new Bridge(
            transport: $this->app->make(Transport::class),
            pollInterval: (int) $this->config()->get('bridge.poll.interval', 2),
            pollTimeout: (int) $this->config()->get('bridge.poll.timeout', 300),
            stepsTimeout: (int) $this->config()->get('bridge.timeout.steps', 180),
            scrapeTimeout: (int) $this->config()->get('bridge.timeout.scrape', 90),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/bridge.php' => $this->app->configPath('bridge.php'),
            ], 'bridge-config');
        }
    }

    /**
     * Fail at resolution with the name of the missing variable.
     *
     * Left to fall through, a missing base URL becomes a request to a relative path
     * and a confusing connection error; a missing key becomes a 401 that reads as
     * a revoked key rather than an unconfigured one.
     */
    private function requiredConfig(string $key, string $envVariable): string
    {
        $value = $this->config()->get($key);

        if (! is_string($value) || $value === '') {
            throw new BridgeException("Bridge is not configured: set {$envVariable} (config [{$key}]).");
        }

        return $value;
    }

    private function config(): Repository
    {
        return $this->app->make(Repository::class);
    }
}
