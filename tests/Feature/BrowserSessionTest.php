<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use SystemsX\Bridge\Bridge;
use SystemsX\Bridge\Exceptions\SessionExpiredException;
use SystemsX\Bridge\Exceptions\StepFailedException;

/*
|--------------------------------------------------------------------------
| Driving a browser
|--------------------------------------------------------------------------
|
| The scenarios here are the ones from the original sketch, because those are what the
| API was designed against.
|
| The load-bearing assertion in most of them is the request count. A chain that behaves
| correctly while sending one request per step would pass every behavioural test and
| still be the wrong thing — Bridge builds a fresh execution context per request, so
| collected data would not carry, and every step would pay its own lock and websocket
| handshake.
|
*/

test('it spawns a browser and hands back a session', function (): void {
    Bridge::fake();

    $browser = bridge()->spawn();

    expect($browser->token)->toStartWith('bs_');
});

/**
 * Five mutators and one read: one request.
 */
test('a chain of mutators costs one request', function (): void {
    $bridge = Bridge::fake()->answers('can_see_text', ['seen' => false]);

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test/login')
        ->type('input[name="username"]', 'username')
        ->type('input[name="password"]', 'password')
        ->click('button[name="submit"]')
        ->wait(1500);

    expect($bridge->batchCount($browser->token))->toBe(0);

    $browser->canSeeText('Username / Password incorrect');

    expect($bridge->batchCount($browser->token))->toBe(1);
});

test('nothing is sent until a read or a close', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn();
    $browser->navigate('https://provider.test')->click('#go');

    expect($bridge->stepsFor($browser->token))->toBe([]);

    $browser->close();

    expect($bridge->batchCount($browser->token))->toBe(1);
});

/**
 * A caller ending with ->click(…)->close() means for the click to happen.
 */
test('closing flushes what is queued first', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn();
    $browser->click('a[href="mybooking"]')->close();

    $bridge->assertDrove($browser->token, 'click')
        ->assertSessionClosed($browser->token);
});

/**
 * The names the sketch used map onto Bridge's action types, which are not the same
 * words. type() is `input`, wait() is `sleep`.
 */
test('the fluent names map onto bridge action types', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test')
        ->type('#q', 'hello')
        ->click('#go')
        ->wait(1500)
        ->waitFor('#results')
        ->close();

    $bridge->assertDroveInOrder($browser->token, [
        'navigate', 'input', 'click', 'sleep', 'wait_for_element',
    ]);

    $bridge->assertDrove($browser->token, 'input', fn (array $values): bool => $values['selector'] === '#q' && $values['value'] === 'hello');
    $bridge->assertDrove($browser->token, 'sleep', fn (array $values): bool => $values['duration'] === 1500);
});

/*
|--------------------------------------------------------------------------
| Reads
|--------------------------------------------------------------------------
*/

test('it reads the page content', function (): void {
    Bridge::fake()->answers('get_page_content', ['content' => '<html>hi</html>', 'truncated' => false]);

    expect(bridge()->spawn()->navigate('https://provider.test')->getPageContent())
        ->toBe('<html>hi</html>');
});

test('it reads the page url', function (): void {
    Bridge::fake()->answers('get_page_url', ['url' => 'https://provider.test/account']);

    expect(bridge()->spawn()->getPageUrl())->toBe('https://provider.test/account');
});

test('it answers whether text is visible', function (): void {
    Bridge::fake()->answers('can_see_text', ['seen' => true]);

    expect(bridge()->spawn()->canSeeText('Welcome back'))->toBeTrue();
});

/**
 * Not seeing the text is false, not an exception — a caller branches on it.
 */
test('text that is absent is false rather than a failure', function (): void {
    Bridge::fake()->answers('can_see_text', ['seen' => false]);

    expect(bridge()->spawn()->canSeeText('Nope'))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| The sketch's scenarios
|--------------------------------------------------------------------------
*/

/**
 * Handle a login attempt that fails once, then retry with the right password.
 *
 * The branch is the point: canSeeText() has to flush and answer mid-chain, so a caller
 * can decide what to do next.
 */
test('it handles a failed login and then a correct one', function (): void {
    $bridge = Bridge::fake()->answers('can_see_text', ['seen' => true]);

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test/login')
        ->type('input[name="username"]', 'username')
        ->type('input[name="password"]', 'password')
        ->click('button[name="submit"]')
        ->wait(1500);

    expect($browser->canSeeText('Username / Password incorrect'))->toBeTrue();

    $browser->type('input[name="password"]', 'p4ssword')
        ->click('button[name="submit"]')
        ->wait(1500);

    $browser->click('a[href="mybooking"]')->collect();
    $browser->close();

    // Two batches: the first ends at the canSeeText, the second at the collect.
    expect($bridge->batchCount($browser->token))->toBe(2);

    $bridge->assertDroveInOrder($browser->token, [
        'navigate', 'input', 'input', 'click', 'sleep', 'can_see_text',
        'input', 'click', 'sleep', 'click', 'collect',
    ]);
});

test('it searches and returns page data', function (): void {
    $bridge = Bridge::fake()->answers('get_page_content', ['content' => '<html>results</html>']);

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test')
        ->type('input[name="q"]', 'This is some text')
        ->click('button[name="submit"]')
        ->wait(1500);

    expect($browser->getPageContent())->toBe('<html>results</html>');

    $browser->close();

    expect($bridge->batchCount($browser->token))->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Sessions
|--------------------------------------------------------------------------
*/

test('it stores a session and gets a key back', function (): void {
    Bridge::fake();

    $key = bridge()->spawn()->navigate('https://provider.test')->storeSession();

    expect($key)->toStartWith('ss_');
});

/**
 * The trap this API exists to hide. Cookies must go in before the request that carries
 * them; localStorage can only be written once a page from the session's own origin is
 * open, because about:blank has no origin. So a single restore before a navigate would
 * silently drop localStorage — and the sketch was written that way.
 */
test('restoring a session expands to two steps either side of the navigate', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn();

    $browser->restoreSession('ss_key')
        ->navigate('https://provider.test/login')
        ->close();

    $bridge->assertDroveInOrder($browser->token, ['restore_session', 'navigate', 'restore_session']);

    $steps = $bridge->stepsFor($browser->token);

    // Cookies first, before anything is navigated.
    expect($steps[0]['values']['cookies'])->toBeTrue()
        ->and($steps[0]['values']['storage'])->toBeFalse()
        // localStorage second, now that there is an origin.
        ->and($steps[2]['values']['cookies'])->toBeFalse()
        ->and($steps[2]['values']['storage'])->toBeTrue()
        ->and($steps[2]['values']['session_key'])->toBe('ss_key');
});

/**
 * Cookies never cross the wire in either direction — a step names a vault key.
 */
test('a restore names a key and never carries cookies', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn();
    $browser->restoreSession('ss_key')->navigate('https://provider.test')->close();

    foreach ($bridge->stepsFor($browser->token) as $step) {
        expect($step['values'])->not->toHaveKey('session');
    }
});

/**
 * A restore with nothing navigated afterwards has restored cookies only. Logged rather
 * than thrown — a site that keeps nothing in localStorage is fine that way — but not
 * silent, because the caller is one navigate() from a working session and would
 * otherwise spend a while wondering why it is signed out.
 */
test('restoring without navigating afterwards is logged', function (): void {
    Bridge::fake();
    Log::spy();

    bridge()->spawn()->restoreSession('ss_key')->flush();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'without a following navigate'))
        ->once();
});

test('a restore followed by a navigate logs nothing', function (): void {
    Bridge::fake();
    Log::spy();

    bridge()->spawn()->restoreSession('ss_key')->navigate('https://provider.test')->close();

    Log::shouldNotHaveReceived('warning');
});

/**
 * The last scenario in the sketch: sign in, store, restore into a fresh browser, and
 * the login URL should redirect away.
 */
test('a restored session is signed in', function (): void {
    $bridge = Bridge::fake()->answers('get_page_url', ['url' => 'https://provider.test/account']);

    $first = bridge()->spawn();
    $first->navigate('https://provider.test/login')
        ->type('input[name="username"]', 'username')
        ->type('input[name="password"]', 'password')
        ->click('button[name="submit"]')
        ->wait(1500);

    $key = $first->storeSession();

    $second = bridge()->spawn();

    $url = $second->restoreSession($key)
        ->navigate('https://provider.test/login')
        ->getPageUrl();

    expect($url)->not->toBe('https://provider.test/login')
        ->and($url)->toBe('https://provider.test/account');

    expect($first->token)->not->toBe($second->token);
});

/*
|--------------------------------------------------------------------------
| Reconnecting and expiry
|--------------------------------------------------------------------------
*/

/**
 * The token is the connection state; nothing about the process is exposed. So picking a
 * session up again costs no request at all, and a token stored against a queued job
 * works as well as one held in memory.
 */
test('reconnecting costs no request', function (): void {
    $bridge = Bridge::fake();

    $token = bridge()->spawn()->token;
    $before = count($bridge->calls());

    $browser = bridge()->reconnect($token);

    expect(count($bridge->calls()))->toBe($before)
        ->and($browser->token)->toBe($token);
});

test('a reconnected session drives the same browser', function (): void {
    $bridge = Bridge::fake();

    $token = bridge()->spawn()->token;

    bridge()->reconnect($token)->click('#go')->close();

    $bridge->assertDrove($token, 'click');
});

/**
 * Recoverable, and typed so a caller can tell it from a rejected key: the answer is to
 * spawn another rather than to check credentials.
 */
test('driving a reaped session raises a session expired error', function (): void {
    Bridge::fake()->expiresSessions();

    expect(fn () => bridge()->reconnect('bs_gone')->click('#go')->flush())
        ->toThrow(SessionExpiredException::class);
});

test('it reports whether a session is still open', function (): void {
    Bridge::fake();

    expect(bridge()->isOpen(bridge()->spawn()->token))->toBeTrue();
});

test('a reaped session is not open', function (): void {
    Bridge::fake()->expiresSessions();

    expect(bridge()->isOpen('bs_gone'))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Eager mode
|--------------------------------------------------------------------------
*/

/**
 * The escape hatch for debugging a provider that misbehaves halfway through a batch.
 */
test('eager mode sends each step as it is queued', function (): void {
    $bridge = Bridge::fake();

    $browser = bridge()->spawn()->eager();

    $browser->navigate('https://provider.test')->click('#go')->wait(500);

    expect($bridge->batchCount($browser->token))->toBe(3);
});

/*
|--------------------------------------------------------------------------
| When a step fails
|--------------------------------------------------------------------------
|
| Batching's one real cost is that a failure surfaces when the queue drains rather than
| at the call that caused it. These are the assertions that the cost was paid down.
|
*/

test('a failing step raises a typed exception naming the action', function (): void {
    Bridge::fake()->failsStep('click', 'Element not found: #go');

    $browser = bridge()->spawn();

    try {
        $browser->navigate('https://provider.test')->click('#go')->close();
        $this->fail('A failing step did not raise.');
    } catch (StepFailedException $e) {
        expect($e->action)->toBe('click')
            ->and($e->index)->toBe(1)
            ->and($e->reason)->toBe('Element not found: #go');
    }
});

/**
 * The whole reason PendingStep captures a backtrace frame. Without it a caller gets
 * "step 2 failed" and has to count method calls backwards to find the line.
 */
test('the exception names the file and line that queued the step', function (): void {
    Bridge::fake()->failsStep('click');

    $browser = bridge()->spawn();

    try {
        $browser->click('#go')->close();
        $this->fail('A failing step did not raise.');
    } catch (StepFailedException $e) {
        expect($e->getMessage())
            ->toContain(basename(__FILE__))
            // The origin must point at this file rather than into the SDK's own
            // Browser directory, which is what the frame walk is for.
            ->not->toContain('src/Browser/BrowserSession.php');
    }
});

/**
 * A batch stops at the first failure, so the steps after it never ran — and the
 * exception carries the ones that did, for a caller working out how far it got.
 */
test('it stops at the first failure and reports how far it got', function (): void {
    $bridge = Bridge::fake()->failsStep('input', 'No such field');

    $browser = bridge()->spawn();

    try {
        $browser->navigate('https://provider.test')
            ->type('#missing', 'hello')
            ->click('#never-reached')
            ->close();
        $this->fail('A failing step did not raise.');
    } catch (StepFailedException $e) {
        expect($e->steps)->toHaveCount(2)
            ->and($e->steps[0]['success'])->toBeTrue()
            ->and($e->steps[1]['success'])->toBeFalse();
    }
});

/**
 * A batch that timed out after its click landed has already changed the page, so
 * replaying it clicks twice.
 */
test('a batch is never retried', function (): void {
    $bridge = Bridge::fake()->failsStep('click');

    $browser = bridge()->spawn();

    try {
        $browser->click('#go')->flush();
    } catch (StepFailedException) {
        // Expected.
    }

    expect($bridge->batchCount($browser->token))->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Timeouts
|--------------------------------------------------------------------------
*/

/**
 * A correctness property, not a preference. A single wait_for_element defaults to 30
 * seconds inside Bridge's driver and a batch may hold several, so a batch given the
 * ordinary 30-second request timeout has the client giving up while the server is still
 * driving — leaving the browser mid-batch and the session locked until its lock lapses.
 *
 * This was wrong: the transport exposed a steps timeout that nothing ever passed, so
 * every batch used the default. Found by driving a slow page for real.
 */
test('a batch is given the longer steps timeout', function (): void {
    $bridge = Bridge::fake();
    config()->set('bridge.timeout.steps', 175);

    $browser = bridge()->spawn();
    $browser->click('#go')->flush();

    expect($bridge->timeoutFor("browsers/{$browser->token}/steps"))->toBe(175);
});

/**
 * Capturing a session attaches to the browser and reads its cookies and localStorage —
 * a round trip to Chrome, not a database read.
 */
test('storing a session is given the longer steps timeout', function (): void {
    $bridge = Bridge::fake();
    config()->set('bridge.timeout.steps', 175);

    $browser = bridge()->spawn();
    $browser->storeSession();

    expect($bridge->timeoutFor("browsers/{$browser->token}/sessions"))->toBe(175);
});

/**
 * An ordinary read is not given the long timeout — a manifest fetch that hangs for three
 * minutes is a hung application, not a patient one.
 */
test('an ordinary request keeps the default timeout', function (): void {
    $bridge = Bridge::fake();

    bridge()->manifest();

    expect($bridge->timeoutFor('manifest'))->toBeNull();
});

/**
 * A reconnected session drives batches too, so it needs the same timeout — it would be
 * easy for it to fall back to the default by being constructed differently.
 */
test('a reconnected session also gets the steps timeout', function (): void {
    $bridge = Bridge::fake();
    config()->set('bridge.timeout.steps', 175);

    $token = bridge()->spawn()->token;

    bridge()->reconnect($token)->click('#go')->flush();

    expect($bridge->timeoutFor("browsers/{$token}/steps"))->toBe(175);
});
