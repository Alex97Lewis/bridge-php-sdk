<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SystemsX\Bridge\Data\BookingRequest;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\RunTimeoutException;
use SystemsX\Bridge\Exceptions\ValidationException;

/*
|--------------------------------------------------------------------------
| Running a playbook
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    Sleep::fake();
});

test('it queues a booking and hands back the hash', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    $run = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678',
        username: 'agent',
        password: 'secret',
    ));

    expect($run->hash)->toBe('abc123')
        ->and($run->status)->toBe('awaiting')
        ->and($run->timeEstimate)->toBe(42.5);
});

/**
 * The credentials belong inside `bookingFields` on the wire, because that is where
 * Bridge's ProviderBookingRequestData lifts them from, and the provider arrives as
 * `type`. Neither name is one a developer using this package should ever see, so
 * the translation is pinned here.
 */
test('it sends the payload shape bridge expects', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678',
        username: 'agent',
        password: 'secret',
        fields: ['lastName' => 'Smith', 'dateOfBirth' => '1990-01-01'],
        returnUrl: 'https://example.test/callback',
    ));

    Http::assertSent(function (Request $request): bool {
        if (! str_ends_with($request->url(), '/playbooks/booking')) {
            return false;
        }

        return $request['type'] === 'jet2'
            && $request['bookingReference'] === '12345678'
            && $request['bookingFields']['username'] === 'agent'
            && $request['bookingFields']['password'] === 'secret'
            && $request['bookingFields']['lastName'] === 'Smith'
            && $request['bookingFields']['dateOfBirth'] === '1990-01-01'
            && $request['returnUrl'] === 'https://example.test/callback';
    });
});

/**
 * The key travels as a bearer token, which keeps it out of query strings and
 * access logs. Bridge still accepts the older `api_key` parameter, but this
 * package does not send it.
 */
test('it authenticates with a bearer token', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '1', username: 'a', password: 'b',
    ));

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-api-key')
        && $request->hasHeader('X-Bridge-Sdk-Version', '1')
        && ! isset($request['api_key']));
});

test('it accepts a loose array as well as a request object', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    // The shape from the original sketch, plus a provider field alongside rather
    // than nested — BookingRequest::from() treats anything it does not recognise
    // as a provider field.
    bridge()->runPlaybook('jet2', PlaybookType::Booking, [
        'username' => '12345',
        'password' => '54321',
        'bookingReference' => '0123456789',
        'lastName' => 'Smith',
        'dateOfBirth' => '1990-01-01',
    ]);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/playbooks/booking')
        && $request['bookingReference'] === '0123456789'
        && $request['bookingFields']['lastName'] === 'Smith');
});

/*
|--------------------------------------------------------------------------
| Client-side validation
|--------------------------------------------------------------------------
|
| The requirement comes from the manifest, so a provider gaining a required field
| does not need a release of this package. What it saves is a round trip and a run
| Bridge would open only to hard-fail.
|
*/

test('it refuses a booking missing a field the provider requires', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    expect(fn () => bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678',
        username: 'agent',
        password: 'secret',
    )))->toThrow(ValidationException::class);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/playbooks/booking'));
});

test('the refusal names the field and the provider', function (): void {
    fakeBridge();

    try {
        bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
            bookingReference: '12345678', username: 'agent', password: 'secret',
        ));
    } catch (ValidationException $e) {
        expect($e->errors)->toHaveKeys(['fields.lastName', 'fields.dateOfBirth'])
            ->and($e->messages()[0])->toContain('jet2')
            ->and($e->messages()[0])->toContain('lastName');

        return;
    }

    $this->fail('The incomplete booking was accepted.');
});

test('a provider with no extra fields needs only credentials', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    $run = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ));

    expect($run->hash)->toBe('abc123');
});

test('an email address stands in for a username', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678',
        password: 'secret',
        emailAddress: 'agent@example.test',
    ));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/playbooks/booking')
        && $request['bookingFields']['email_address'] === 'agent@example.test'
        && ! isset($request['bookingFields']['username']));
});

test('validation can be skipped for a caller that would rather bridge decided', function (): void {
    fakeBridge(['bridge.test/external/v1/playbooks/booking' => acceptedRun()]);

    $run = bridge()->runPlaybook(
        'jet2',
        PlaybookType::Booking,
        new BookingRequest(bookingReference: '1', username: 'a', password: 'b'),
        validate: false,
    );

    expect($run->hash)->toBe('abc123');
});

/*
|--------------------------------------------------------------------------
| Waiting for a result
|--------------------------------------------------------------------------
*/

test('it waits for a run to finish', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => acceptedRun(),
        'bridge.test/external/v1/runs/abc123' => Http::sequence()
            ->push(runPayload(['status' => 'awaiting', 'result' => []]), 200, ['X-Bridge-Api-Version' => '1'])
            ->push(runPayload(['status' => 'running', 'result' => []]), 200, ['X-Bridge-Api-Version' => '1'])
            ->push(runPayload(), 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    $result = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ))->wait();

    expect($result->isComplete())->toBeTrue()
        ->and($result->isFinished())->toBeTrue()
        ->and($result->get('reference'))->toBe('12345678');
});

/**
 * A run refused before it was ever dispatched is finished by the time the caller
 * asks, so the first read has to happen before the first sleep. Sleeping first
 * charged the caller for an answer already written.
 */
test('it reads before it sleeps', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => acceptedRun(),
        'bridge.test/external/v1/runs/abc123' => runResponse(['status' => 'failed', 'error' => 'Login details are incorrect.']),
    ]);

    $result = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ))->wait();

    expect($result->hasFailed())->toBeTrue()
        ->and($result->error)->toBe('Login details are incorrect.');

    Sleep::assertNeverSlept();
});

test('it gives up after the poll timeout and says where the run went', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/booking' => acceptedRun(),
        'bridge.test/external/v1/runs/abc123' => runResponse(['status' => 'running', 'result' => []]),
    ]);

    $run = bridge()->runPlaybook('tui', PlaybookType::Booking, new BookingRequest(
        bookingReference: '12345678', username: 'agent', password: 'secret',
    ));

    try {
        $run->wait(timeout: 1);
        $this->fail('wait() returned for a run that never finished.');
    } catch (RunTimeoutException $e) {
        expect($e->hash)->toBe('abc123')
            ->and($e->getMessage())->toContain('abc123');
    }
});

/*
|--------------------------------------------------------------------------
| Reading a run and a schema
|--------------------------------------------------------------------------
*/

test('it reads a run by hash', function (): void {
    fakeBridge(['bridge.test/external/v1/runs/abc123' => runResponse()]);

    $result = bridge()->run('abc123');

    expect($result->hash)->toBe('abc123')
        ->and($result->isComplete())->toBeTrue()
        ->and($result->toArray())->toBe(['reference' => '12345678']);
});

test('it reads a provider search schema', function (): void {
    fakeBridge([
        'bridge.test/external/v1/providers/tui/schema' => Http::response([
            'provider' => 'tui',
            'schema' => ['cruise' => ['options' => ['departure' => ['Southampton']]]],
        ], 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    expect(bridge()->schema('tui'))
        ->toBe(['cruise' => ['options' => ['departure' => ['Southampton']]]]);
});

test('a schema playbook cannot be run on request', function (): void {
    fakeBridge();

    expect(fn () => bridge()->runPlaybook('tui', PlaybookType::Schema, []))
        ->toThrow(SystemsX\Bridge\Exceptions\BridgeException::class);
});
