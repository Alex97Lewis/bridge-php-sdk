<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\ValidationException;

/*
|--------------------------------------------------------------------------
| Running a search
|--------------------------------------------------------------------------
|
| A search takes an array rather than a value object. Its payload is
| provider-specific — the accepted departures, destinations and durations come
| from that provider's scraped schema, which schema() reads — so a fixed DTO would
| only get in the way.
|
*/

beforeEach(function (): void {
    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function searchPayload(array $overrides = []): array
{
    return [
        'search_type' => 'accommodation',
        'departure' => 'Manchester',
        'destination' => 'Majorca',
        'when' => '2026-10-01',
        'duration' => '7',
        'adults' => 2,
        'bookingFields' => ['username' => 'agent', 'password' => 'secret'],
        ...$overrides,
    ];
}

test('it queues a search and hands back the hash', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/search' => acceptedRun('search-hash', null)]);

    $run = bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload());

    expect($run->hash)->toBe('search-hash')
        ->and($run->status)->toBe('awaiting')
        ->and($run->timeEstimate)->toBeNull();
});

/**
 * The provider goes on as `type`, which is what the endpoint validates, and the
 * rest of the payload passes through untouched — the SDK has no business
 * second-guessing a shape driven by the provider's own schema.
 */
test('it sends the provider as type and passes the rest through', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/search' => acceptedRun('search-hash')]);

    bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload());

    Http::assertSent(function (Request $request): bool {
        if (! str_ends_with($request->url(), '/playbooks/search')) {
            return false;
        }

        return $request['type'] === 'tui'
            && $request['search_type'] === 'accommodation'
            && $request['departure'] === 'Manchester'
            && $request['destination'] === 'Majorca'
            && $request['duration'] === '7'
            && $request['adults'] === 2
            && $request['bookingFields']['username'] === 'agent';
    });
});

/**
 * A search never touches the manifest: there is nothing provider-specific for this
 * package to check, because only Bridge holds the schema a search is validated
 * against. So no manifest fetch, and one request rather than two.
 */
test('a search does not fetch the manifest', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/search' => acceptedRun('search-hash')]);

    bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload());

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/manifest'));
});

test('it waits for a search to finish', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/search' => acceptedRun('search-hash'),
        'bridge.test/external/v1/runs/search-hash' => Http::sequence()
            ->push(runPayload(['hash' => 'search-hash', 'status' => 'running', 'result' => []]), 200, ['X-Bridge-Api-Version' => '1'])
            ->push(runPayload([
                'hash' => 'search-hash',
                'result' => ['reference' => 'SRCH-1', 'results' => [['price' => 1200]]],
            ]), 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    $result = bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload())->wait();

    expect($result->isComplete())->toBeTrue()
        ->and($result->get('results.0.price'))->toBe(1200);
});

/**
 * The search endpoint answers a validation failure with the legacy flat envelope,
 * because it reuses StoreSearchRequest and that request owns its
 * failedValidation(). The booking endpoint uses Laravel's field-keyed shape. This
 * package reads both, which is the whole reason ErrorTranslator normalises them —
 * and this test is what proves it does for the shape search actually sends.
 */
test('it reads the flat envelope the search endpoint answers with', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/search' => Http::response([
            'errors' => [
                'The departure contains an invalid value: Narnia. Available options are: Manchester',
            ],
        ], 422, ['X-Bridge-Api-Version' => '1']),
    ]);

    try {
        bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload(['departure' => 'Narnia']));
        $this->fail('An invalid departure was accepted.');
    } catch (ValidationException $e) {
        expect($e->messages())->toHaveCount(1)
            ->and($e->messages()[0])->toContain('Available options are: Manchester');
    }
});

test('a queued search is never replayed', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/search' => Http::response(['message' => 'Search creation failed.'], 500),
    ]);

    expect(fn () => bridge()->runPlaybook('tui', PlaybookType::Search, searchPayload()))
        ->toThrow(SystemsX\Bridge\Exceptions\TransportException::class);

    Http::assertSentCount(1);
});
