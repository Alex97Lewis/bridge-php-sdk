<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use SystemsX\Bridge\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * The manifest a fake Bridge answers with, shaped as ManifestController builds it.
 *
 * jet2 is here because it is the one provider with required booking fields, which
 * is what makes client-side validation worth testing.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fakeManifest(array $overrides = []): array
{
    return [
        'api_version' => 1,
        'playbooks' => [
            'booking' => ['cl', 'jet2', 'msc', 'pc', 'po', 'royalcaribbean', 'tui'],
            'schema' => ['jet2', 'msc', 'tui'],
            'search' => ['easyjet', 'jet2', 'msc', 'tui'],
        ],
        'providers' => [
            'jet2' => [
                'playbooks' => ['booking', 'search'],
                'booking_fields' => [
                    'lastName' => ['required' => true],
                    'dateOfBirth' => ['required' => true],
                ],
            ],
            'tui' => [
                'playbooks' => ['booking', 'search'],
                'booking_fields' => [],
            ],
        ],
        'limits' => [
            'run_timeout_seconds' => 300,
            'browser_pool_size' => 3,
        ],
        ...$overrides,
    ];
}

/**
 * Fake the manifest endpoint, which anything validating a booking will fetch.
 *
 * @param  array<string, mixed>  $responses  Extra url pattern => response pairs.
 */
function fakeBridge(array $responses = []): void
{
    Http::fake([
        'bridge.test/external/v1/manifest' => Http::response(fakeManifest(), 200, [
            'X-Bridge-Api-Version' => '1',
        ]),
        ...$responses,
    ]);
}

/**
 * A 202 as PlaybookRunController::accepted() writes it.
 *
 * @return Illuminate\Http\Client\Response
 */
function acceptedRun(string $hash = 'abc123', ?float $estimate = 42.5)
{
    return Http::response([
        'hash' => $hash,
        'status' => 'awaiting',
        'time_estimate' => $estimate,
    ], 202, ['X-Bridge-Api-Version' => '1']);
}

/**
 * A run as BookingResource renders it. Note there is no `data` envelope —
 * Bridge calls JsonResource::withoutWrapping().
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function runPayload(array $overrides = []): array
{
    return [
        'hash' => 'abc123',
        'status' => 'complete',
        'result' => ['reference' => '12345678'],
        'error' => null,
        'fatal' => false,
        'can_retry' => false,
        'finished_at' => '2026-08-18T10:00:00.000000Z',
        ...$overrides,
    ];
}

/**
 * The same, wrapped for Http::fake(). Kept separate from runPayload() because a
 * faked response is a promise and cannot be read back with ->json().
 *
 * @param  array<string, mixed>  $overrides
 * @return Illuminate\Http\Client\Response
 */
function runResponse(array $overrides = [])
{
    return Http::response(runPayload($overrides), 200, ['X-Bridge-Api-Version' => '1']);
}
