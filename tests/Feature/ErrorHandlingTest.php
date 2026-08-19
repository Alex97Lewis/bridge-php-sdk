<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SystemsX\Bridge\Data\BookingRequest;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\ApiVersionMismatchException;
use SystemsX\Bridge\Exceptions\AuthenticationException;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Exceptions\TooManySessionsException;
use SystemsX\Bridge\Exceptions\TransportException;
use SystemsX\Bridge\Exceptions\ValidationException;

/*
|--------------------------------------------------------------------------
| Turning a failed response into something catchable
|--------------------------------------------------------------------------
|
| Bridge emits two validation envelopes. The versioned API uses Laravel's
| field-keyed shape; /external/deploy/booking and /external/deploy/search use a
| flat list of strings that cannot say which field was wrong. Both are normalised
| here, because a client should not have to know which endpoint it hit.
|
*/

/**
 * @param  array<string, mixed>  $body
 */
function failing(array $body, int $status): void
{
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => Http::response($body, $status, [
            'X-Bridge-Api-Version' => '1',
        ]),
    ]);
}

function attemptBooking(): void
{
    bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ));
}

test('it reads the field-keyed envelope the versioned api uses', function (): void {
    failing([
        'message' => 'The type field is required.',
        'errors' => ['type' => ['The type field is required.']],
    ], 422);

    try {
        attemptBooking();
        $this->fail('A 422 did not raise.');
    } catch (ValidationException $e) {
        expect($e->errors)->toBe(['type' => ['The type field is required.']])
            ->and($e->getMessage())->toBe('The type field is required.');
    }
});

/**
 * The legacy shape. There is no field to attribute these to, so they collect
 * under '_' rather than being dropped or guessed at.
 */
test('it reads the flat envelope the legacy endpoints use', function (): void {
    failing([
        'errors' => [
            'Booking reference has been attempted with the same incorrect credentials too many times.',
        ],
    ], 422);

    try {
        attemptBooking();
        $this->fail('A 422 did not raise.');
    } catch (ValidationException $e) {
        expect($e->errors)->toHaveKey('_')
            ->and($e->messages())->toHaveCount(1)
            ->and($e->messages()[0])->toContain('incorrect credentials');
    }
});

test('a rejected key is an authentication failure', function (): void {
    failing(['error' => 'Invalid authentication.'], 401);

    expect(fn () => attemptBooking())
        ->toThrow(AuthenticationException::class, 'Invalid authentication.');
});

test('a server failure is a transport failure', function (): void {
    failing(['message' => 'Booking creation failed.'], 500);

    expect(fn () => attemptBooking())->toThrow(TransportException::class);
});

/**
 * A proxy in front of Bridge answers with HTML, not JSON. Failing to decode is
 * expected here rather than exceptional, and must still produce a typed exception.
 */
test('a non-json failure still arrives typed', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => Http::response('<html>502 Bad Gateway</html>', 502),
    ]);

    expect(fn () => attemptBooking())->toThrow(TransportException::class);
});

test('an unknown path is a plain bridge exception', function (): void {
    failing(['message' => 'Not Found'], 404);

    expect(fn () => attemptBooking())->toThrow(BridgeException::class);
});

/*
|--------------------------------------------------------------------------
| Version negotiation
|--------------------------------------------------------------------------
*/

test('it refuses a bridge newer than it understands', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => Http::response(
            ['hash' => 'abc123', 'status' => 'awaiting'],
            202,
            ['X-Bridge-Api-Version' => '2'],
        ),
    ]);

    expect(fn () => attemptBooking())
        ->toThrow(ApiVersionMismatchException::class, 'Upgrade systemsxteam/bridge-php-sdk');
});

/**
 * The header arrived with v1, so a Bridge that sends none cannot be newer than
 * this package — it is older, and treating a missing header as a mismatch would
 * refuse to talk to a deployment that works.
 */
test('it tolerates a bridge that sends no version header', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => Http::response(
            ['hash' => 'abc123', 'status' => 'awaiting'],
            202,
        ),
    ]);

    expect(bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    ))->hash)->toBe('abc123');
});

/*
|--------------------------------------------------------------------------
| Retries
|--------------------------------------------------------------------------
|
| Not a global policy. A run request that is replayed queues a second run and
| books twice; a read is free to retry.
|
*/

test('a queued run is never replayed', function (): void {
    failing(['message' => 'Booking creation failed.'], 500);

    expect(fn () => attemptBooking())->toThrow(TransportException::class);

    // One manifest fetch, one booking attempt, and no second attempt.
    Http::assertSentCount(2);
});

test('a read is retried', function (): void {
    Http::fake([
        'bridge.test/external/v1/runs/abc123' => Http::sequence()
            ->push(['message' => 'upstream hiccup'], 500)
            ->push(runPayload(), 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    expect(bridge()->run('abc123')->isComplete())->toBeTrue();

    Http::assertSentCount(2);
});

test('it names the endpoint it could not reach', function (): void {
    Http::fake(fn (Request $request) => throw new Illuminate\Http\Client\ConnectionException('Connection refused'));

    expect(fn () => bridge()->manifest())
        ->toThrow(TransportException::class, 'manifest');
});

/*
|--------------------------------------------------------------------------
| Holding too many browsers
|--------------------------------------------------------------------------
*/

/**
 * Typed separately because it is the one refusal a caller can usually act on. Its usual
 * cause is a chain that threw part-way and left its session open — with the default
 * allowance of one, that blocks the next spawn until Bridge reaps it. Found by doing
 * exactly that against a real Bridge.
 */
test('holding too many sessions is its own exception', function (): void {
    Http::fake([
        'bridge.test/external/v1/browsers' => Http::response([
            'message' => 'This API key already holds 1 browser session(s), its limit of 1. Close one first.',
        ], 429, ['X-Bridge-Api-Version' => '1']),
    ]);

    try {
        bridge()->spawn();
        $this->fail('A 429 did not raise.');
    } catch (TooManySessionsException $e) {
        expect($e->getMessage())
            ->toContain('its limit of 1')
            // The message has to say what to do, because the caller cannot see the
            // token of the session that is holding the allowance.
            ->toContain('finally');
    }
});

test('it is still catchable as a bridge exception', function (): void {
    Http::fake([
        'bridge.test/external/v1/browsers' => Http::response(['message' => 'Too many.'], 429),
    ]);

    expect(fn () => bridge()->spawn())->toThrow(BridgeException::class);
});
