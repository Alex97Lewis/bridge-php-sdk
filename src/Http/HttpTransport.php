<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SystemsX\Bridge\Exceptions\ApiVersionMismatchException;
use SystemsX\Bridge\Exceptions\TransportException;

/**
 * The real transport: Laravel's HTTP client against /external/v1.
 *
 * Two things happen here that are easy to miss elsewhere. The API key travels as
 * a bearer token, not as the `api_key` body parameter the older
 * /external/deploy routes require — that keeps keys out of query strings and
 * access logs. And every response is checked for Bridge's API version header, so
 * a Bridge that has moved on fails with a clear message rather than as a missing
 * array key deep inside a response object.
 */
final class HttpTransport implements Transport
{
    /**
     * The API version this SDK was written against. Bumped only for a breaking
     * change to the /external/v1 contract, alongside the manifest snapshot.
     */
    public const int API_VERSION = 1;

    private const string VERSION_HEADER = 'X-Bridge-Api-Version';

    /** Attempts, including the first, for a request marked Retry::Safe. */
    private const int SAFE_ATTEMPTS = 3;

    private const int RETRY_BACKOFF_MS = 250;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout = 30,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], Retry $retry = Retry::Safe): array
    {
        return $this->send($path, fn (PendingRequest $request): Response => $request->get($path, $query), $retry);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], Retry $retry = Retry::Never, ?int $timeout = null): array
    {
        return $this->send(
            $path,
            fn (PendingRequest $request): Response => $request->post($path, $payload),
            $retry,
            $timeout,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path, Retry $retry = Retry::Safe): array
    {
        return $this->send($path, fn (PendingRequest $request): Response => $request->delete($path), $retry);
    }

    /**
     * @param  callable(PendingRequest): Response  $dispatch
     * @return array<string, mixed>
     */
    private function send(string $path, callable $dispatch, Retry $retry, ?int $timeout = null): array
    {
        $request = $this->request($timeout ?? $this->timeout, $retry);

        try {
            $response = $dispatch($request);
        } catch (ConnectionException $e) {
            // Raised by the client for a refused connection or an exhausted
            // timeout. Bridge was never reached, so nothing has happened on its
            // side — which is the one failure a Retry::Never caller can treat as
            // clean.
            throw new TransportException("Could not reach Bridge at [{$path}]: ".$e->getMessage(), previous: $e);
        }

        $this->assertVersion($response);

        if ($response->failed()) {
            ErrorTranslator::throw($response, $path);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new TransportException("Bridge answered [{$path}] with something that was not a JSON object.");
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    private function request(int $timeout, Retry $retry): PendingRequest
    {
        $request = Http::baseUrl(mb_rtrim($this->baseUrl, '/').'/external/v1')
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->withHeader('X-Bridge-Sdk-Version', (string) self::API_VERSION)
            ->timeout($timeout);

        if ($retry === Retry::Safe) {
            // throw: false so a run of failures still lands in the translator
            // below and becomes a typed exception rather than a RequestException.
            $request->retry(self::SAFE_ATTEMPTS, self::RETRY_BACKOFF_MS, throw: false);
        }

        return $request;
    }

    /**
     * A Bridge older than this SDK sends no version header at all, which is
     * treated as the version we know rather than as a mismatch — the header was
     * introduced with v1 and a missing one cannot be newer.
     */
    private function assertVersion(Response $response): void
    {
        $header = $response->header(self::VERSION_HEADER);

        if ($header === '') {
            return;
        }

        $version = (int) $header;

        if ($version > self::API_VERSION) {
            throw new ApiVersionMismatchException($version, self::API_VERSION);
        }
    }
}
