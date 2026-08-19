<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use SystemsX\Bridge\Bridge;
use SystemsX\Bridge\Data\BookingRequest;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\ValidationException;

/*
|--------------------------------------------------------------------------
| Bridge::fake()
|--------------------------------------------------------------------------
|
| What a consuming application's tests use, so they need neither a running Bridge
| nor a real Chrome — and neither knowledge of Bridge's URL structure, which is
| what Http::fake() would have forced them to hardcode.
|
*/

test('it answers a run without a bridge', function (): void {
    $bridge = Bridge::fake()->completes('jet2', ['reference' => '12345678']);

    $result = bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ))->wait();

    expect($result->isComplete())->toBeTrue()
        ->and($result->get('reference'))->toBe('12345678');

    $bridge->assertRanPlaybook('jet2', PlaybookType::Booking);
});

test('nothing reaches the network', function (): void {
    Http::preventStrayRequests();
    Bridge::fake()->completes('tui');

    bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    ))->wait();
})->throwsNoExceptions();

/**
 * The client is real, so the payload asserted here is the one that would have gone
 * over the wire — including the translation of credentials into `bookingFields`
 * that a stubbed client could have got wrong without anyone noticing.
 */
test('the recorded payload is the one that would have been sent', function (): void {
    $bridge = Bridge::fake()->completes('jet2');

    bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '0123456789',
        username: '12345',
        password: '54321',
        fields: ['lastName' => 'Smith'],
    ));

    $bridge->assertRanPlaybook(
        'jet2',
        PlaybookType::Booking,
        fn (array $payload): bool => $payload['bookingReference'] === '0123456789'
            && $payload['bookingFields']['username'] === '12345'
            && $payload['bookingFields']['lastName'] === 'Smith',
    );
});

test('it scripts a failed run', function (): void {
    Bridge::fake()->fails('tui', 'Login details are incorrect.');

    $result = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    ))->wait();

    expect($result->hasFailed())->toBeTrue()
        ->and($result->error)->toBe('Login details are incorrect.');
});

test('it counts runs', function (): void {
    $bridge = Bridge::fake()->completes('tui');

    foreach (['1', '2'] as $reference) {
        bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
            bookingReference: $reference, username: 'a', password: 'b',
        ));
    }

    $bridge->assertRanPlaybookTimes('tui', PlaybookType::Booking, 2);
});

test('it asserts nothing ran', function (): void {
    Bridge::fake()->assertNothingRan();
});

/**
 * By default a faked Bridge declares no providers, so validation checks only the
 * reference and credentials. requires() is how a test covers the branch where this
 * package refuses a booking before sending it.
 */
test('it can require a provider field so the refusal branch is testable', function (): void {
    $bridge = Bridge::fake()->requires('jet2', ['lastName']);

    expect(fn () => bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    )))->toThrow(ValidationException::class);

    $bridge->assertNothingRan();
});

test('a provider with no declared requirements needs only credentials', function (): void {
    $bridge = Bridge::fake()->completes('jet2');

    bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    ));

    $bridge->assertRanPlaybook('jet2', PlaybookType::Booking);
});

test('it answers a scripted search schema', function (): void {
    Bridge::fake()->withSchema('tui', ['cruise' => ['options' => ['departure' => ['Southampton']]]]);

    expect(bridge()->schema('tui'))
        ->toBe(['cruise' => ['options' => ['departure' => ['Southampton']]]]);
});

test('it records searches as well as bookings', function (): void {
    $bridge = Bridge::fake()->completes('tui', ['results' => []]);

    bridge()->runPlaybook('tui', PlaybookType::Search, [
        'search_type' => 'accommodation',
        'departure' => 'Manchester',
    ]);

    $bridge->assertRanPlaybook('tui', PlaybookType::Search, fn (array $payload): bool => $payload['departure'] === 'Manchester');
});

test('a run can be read back by the hash the fake gave it', function (): void {
    $bridge = Bridge::fake()->completes('tui', ['reference' => 'ABC']);

    bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: 'ABC', username: 'a', password: 'b',
    ));

    $hash = $bridge->hashFor('tui');

    expect($hash)->not->toBeNull()
        ->and(bridge()->run((string) $hash)->get('reference'))->toBe('ABC');
});

/**
 * A path the fake does not know is an error naming it, rather than an empty array that
 * reads as a legitimate answer — which would let a test pass against a client calling
 * an endpoint that does not exist.
 */
test('an unknown endpoint says so', function (): void {
    Bridge::fake();

    expect(fn () => bridge_transport()->get('elephants'))
        ->toThrow(SystemsX\Bridge\Exceptions\BridgeException::class, 'BridgeFake has no answer');
});
