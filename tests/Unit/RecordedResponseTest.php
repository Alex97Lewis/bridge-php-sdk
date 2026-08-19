<?php

declare(strict_types=1);

use SystemsX\Bridge\Data\Manifest;
use SystemsX\Bridge\Data\RunResult;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Http\ErrorTranslator;

/*
|--------------------------------------------------------------------------
| Parsing what Bridge actually sends
|--------------------------------------------------------------------------
|
| The fixtures under tests/Fixtures/http are written by Bridge's own feature tests, not by
| hand. That direction is the point: a hand-written fixture starts accurate and rots
| silently, so a response shape can change in Bridge while this package's tests keep
| passing against a shape nothing serves any more.
|
| Values that vary per recording — hashes, timestamps, faker names — are not asserted.
| What is asserted is that the parsers read the keys that are really there.
|
| Regenerate with, from the Bridge repository:
|
|     BRIDGE_RECORD_FIXTURES=1 php artisan test --testsuite=Feature
|
*/

/**
 * @return array{status: int, body: array<string, mixed>}
 */
function recorded(string $name): array
{
    $path = __DIR__.'/../Fixtures/http/'.$name.'.json';

    expect($path)->toBeReadableFile("Fixture [{$name}] is missing. Re-record it from Bridge.");

    /** @var array{status: int, body: array<string, mixed>} $fixture */
    $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    return $fixture;
}

test('it parses a queued run', function (): void {
    $fixture = recorded('playbooks-booking-accepted');

    expect($fixture['status'])->toBe(202)
        ->and($fixture['body'])->toHaveKeys(['hash', 'status', 'time_estimate'])
        ->and($fixture['body']['status'])->toBe('awaiting');
});

test('it parses a completed run', function (): void {
    $result = RunResult::fromResponse(recorded('runs-show-complete')['body']);

    expect($result->hash)->not->toBe('')
        ->and($result->isComplete())->toBeTrue()
        ->and($result->isFinished())->toBeTrue()
        ->and($result->hasFailed())->toBeFalse()
        ->and($result->get('reference'))->toBe('12345678')
        ->and($result->error)->toBeNull()
        ->and($result->fatal)->toBeFalse();
});

/**
 * The response is deliberately trimmed of the run's configuration, which carries the
 * provider password. Asserted from this side too: if Bridge ever starts sending it again,
 * this package should not be the thing that quietly starts holding credentials.
 */
test('a completed run carries no credentials', function (): void {
    $body = recorded('runs-show-complete')['body'];

    expect($body)->not->toHaveKey('configuration')
        ->and(json_encode($body))->not->toContain('password');
});

/**
 * The manifest drives the SDK's client-side validation, so it has to be readable by the
 * class that reads it rather than merely well-formed.
 */
test('it parses the manifest', function (): void {
    $manifest = Manifest::fromResponse(recorded('manifest')['body']);

    expect($manifest->apiVersion)->toBe(1)
        ->and($manifest->providersFor(PlaybookType::Booking))->toContain('tui', 'jet2')
        ->and($manifest->canRun('jet2', PlaybookType::Booking))->toBeTrue()
        ->and($manifest->canRun('not-a-provider', PlaybookType::Booking))->toBeFalse()
        ->and($manifest->limit('run_timeout_seconds'))->toBeGreaterThan(0);
});

/**
 * The requirement this package refuses an incomplete booking on. Read from the recorded
 * manifest rather than a hand-written one, so a change to jet2's field config in Bridge
 * shows up here.
 */
test('the manifest reports the fields jet2 requires', function (): void {
    $manifest = Manifest::fromResponse(recorded('manifest')['body']);

    expect($manifest->requiredBookingFields('jet2'))
        ->toContain('lastName', 'dateOfBirth');
});

test('the manifest offers only remotely drivable actions', function (): void {
    $body = recorded('manifest')['body'];

    expect($body['actions'])->not->toBeEmpty();

    foreach ($body['actions'] as $action) {
        expect($action)->toHaveKeys(['type', 'inputs', 'remote'])
            ->and($action['remote'])->toBeTrue();
    }

    $types = array_column($body['actions'], 'type');

    // The chain's own vocabulary. If one of these stops being remotely drivable, a
    // method on BrowserSession stops working.
    expect($types)->toContain(
        'navigate', 'click', 'input', 'sleep', 'wait_for_element',
        'can_see_text', 'get_page_url', 'get_page_content', 'restore_session',
        // scrape is the one that would fail most quietly: BrowserSession::scrape()
        // is how a caller reads a page behind a login, and a non-remote action
        // would take the whole batch down with it.
        'scrape',
    );
});

/*
|--------------------------------------------------------------------------
| Both error envelopes
|--------------------------------------------------------------------------
|
| Bridge emits two, and this package exists partly to hide that. These fixtures are one of
| each, recorded from the endpoints that really emit them.
|
*/

test('it reads the field-keyed envelope from a booking', function (): void {
    $fixture = recorded('playbooks-booking-invalid');

    expect($fixture['status'])->toBe(422)
        ->and($fixture['body'])->toHaveKeys(['message', 'errors']);

    $exception = translate($fixture);

    expect($exception->errors)->toHaveKeys(['type', 'bookingReference', 'bookingFields'])
        ->and($exception->errors['type'][0])->toBeString();
});

test('it reads the flat envelope from a search', function (): void {
    $fixture = recorded('playbooks-search-invalid');

    expect($fixture['status'])->toBe(422);

    // A flat list: integer keys, no field names. There is nothing to attribute these to,
    // so they collect under '_' rather than being dropped or guessed at.
    expect(array_keys($fixture['body']['errors']))->each->toBeInt();

    $exception = translate($fixture);

    expect($exception->errors)->toHaveKey('_')
        ->and($exception->messages())->not->toBeEmpty();
});

/**
 * Run a recorded failure through the real translator.
 *
 * @param  array{status: int, body: array<string, mixed>}  $fixture
 */
function translate(array $fixture): SystemsX\Bridge\Exceptions\ValidationException
{
    $response = new Illuminate\Http\Client\Response(
        new GuzzleHttp\Psr7\Response(
            $fixture['status'],
            ['Content-Type' => 'application/json'],
            (string) json_encode($fixture['body']),
        ),
    );

    try {
        ErrorTranslator::throw($response, 'playbooks/booking');
    } catch (SystemsX\Bridge\Exceptions\ValidationException $e) {
        return $e;
    }
}
