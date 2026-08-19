<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use SystemsX\Bridge\BridgeServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [BridgeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // A real-looking base URL so the assertions below can match on it. Nothing
        // reaches the network: every test fakes the HTTP client.
        $app['config']->set('bridge.url', 'https://bridge.test');
        $app['config']->set('bridge.api_key', 'test-api-key');
        $app['config']->set('bridge.poll.interval', 1);
        $app['config']->set('bridge.poll.timeout', 10);
    }
}
