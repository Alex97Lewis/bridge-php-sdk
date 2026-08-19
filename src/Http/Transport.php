<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Http;

/**
 * How the SDK reaches Bridge.
 *
 * Extracted so BridgeFake can stand in for it wholesale in a consuming app's
 * tests, without Http::fake() URL matching leaking into those tests.
 */
interface Transport
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], Retry $retry = Retry::Safe): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], Retry $retry = Retry::Never, ?int $timeout = null): array;

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path, Retry $retry = Retry::Safe): array;
}
