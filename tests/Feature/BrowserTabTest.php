<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SystemsX\Bridge\Bridge;
use SystemsX\Bridge\Browser\BrowserTab;

/*
|--------------------------------------------------------------------------
| Tabs on a held browser
|--------------------------------------------------------------------------
|
| onNewTab() opens a tab on the browser a session already holds, and anything
| chained on what comes back runs there. The session carries on wherever it was.
|
| Every batch a tab sends names the tab, which is what does two jobs at once: it
| keeps the tab off the session's page, and it lets Bridge lock the batch against
| that tab rather than the whole browser — so two tabs no longer wait for each
| other.
|
*/

test('it opens a tab and hands back a handle carrying its id', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    expect($tab)->toBeInstanceOf(BrowserTab::class)
        ->and($tab->targetId)->toBe('tab_fake-1')
        ->and($tab->token)->toBe($browser->token);

    $fake->assertDrove($browser->token, 'open_tab');
});

/**
 * Eager where the chainable methods queue, and it has to be: the id must exist
 * before anything can be addressed to the tab.
 */
test('opening a tab costs one request', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $browser->onNewTab();

    expect($fake->batchCount($browser->token))->toBe(1);
});

test('a tab drives its own page and the session drives its own', function (): void {
    $fake = Bridge::fake()
        ->answers('get_page_url', ['url' => 'https://example.com/session'])
        ->answers('get_page_url', ['url' => 'https://example.com/tab'], 'tab_fake-1');

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    expect($browser->getPageUrl())->toBe('https://example.com/session')
        ->and($tab->getPageUrl())->toBe('https://example.com/tab');

    // open_tab went on the session; the tab's own read went on the tab.
    $fake->assertDroveOnTab($browser->token, 'default', ['open_tab', 'get_page_url'])
        ->assertDroveOnTab($browser->token, 'tab_fake-1', ['get_page_url']);
});

test('a tab batches a chain and its read into one request', function (): void {
    $fake = Bridge::fake()->answers('can_see_text', ['seen' => true]);

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    $seen = $tab->navigate('https://provider.test/login')
        ->type('#username', 'agent')
        ->click('button[type=submit]')
        ->canSeeText('Welcome');

    expect($seen)->toBeTrue();

    $fake->assertDroveOnTab($browser->token, 'tab_fake-1', [
        'navigate', 'input', 'click', 'can_see_text',
    ]);

    // One for open_tab, one for the whole chain above.
    expect($fake->batchCount($browser->token))->toBe(2);
});

test('a second tab is a second handle', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();

    $first = $browser->onNewTab();
    $second = $browser->onNewTab();

    expect($first->targetId)->toBe('tab_fake-1')
        ->and($second->targetId)->toBe('tab_fake-2')
        ->and($first->targetId)->not->toBe($second->targetId);

    $fake->assertDroveOnTab($browser->token, 'default', ['open_tab', 'open_tab']);
});

/**
 * A queue left pending on the session belongs to the session's tab. Without the
 * flush it would go in the same request as the open, and Bridge leaves the driver
 * bound to the tab it has just made — so those steps would run on the new tab.
 */
test('opening a tab first runs anything the session had queued', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test/dashboard');
    $browser->onNewTab();

    $fake->assertDroveOnTab($browser->token, 'default', ['navigate', 'open_tab']);

    // Two requests: the queued navigate, then the open on its own.
    expect($fake->batchCount($browser->token))->toBe(2);
});

test('it reports a tab Bridge would not open', function (): void {
    Bridge::fake()->failsStep('open_tab', 'This browser already has 10 tabs open, its limit of 10. Close one first.');

    $browser = bridge()->spawn();

    expect(fn () => $browser->onNewTab())
        ->toThrow(SystemsX\Bridge\Exceptions\StepFailedException::class, 'its limit of 10');
});

/*
|--------------------------------------------------------------------------
| Closing
|--------------------------------------------------------------------------
*/

test('closing a tab closes the tab and not the browser', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    $tab->close();

    expect($tab->isClosed())->toBeTrue();

    $fake->assertTabClosed('tab_fake-1')
        ->assertSessionNotClosed($browser->token);
});

test('closing a tab flushes what it had queued', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    $tab->navigate('https://example.com/')->close();

    $fake->assertDroveOnTab($browser->token, 'tab_fake-1', ['navigate', 'close_tab']);
});

/**
 * Idempotent, so a caller closing in a finally after an earlier close is not told
 * it has a bug.
 */
test('closing a tab twice sends one close', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    $tab->close();
    $tab->close();

    $fake->assertDroveOnTab($browser->token, 'tab_fake-1', ['close_tab']);
});

test('closing the browser does not need its tabs closing first', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();
    $browser->onNewTab();

    $browser->close();

    $fake->assertSessionClosed($browser->token)
        ->assertTabNotClosed('tab_fake-1');
});

/*
|--------------------------------------------------------------------------
| Pinning, against a real response shape
|--------------------------------------------------------------------------
|
| BridgeFake deliberately withholds target_id for a batch that named no tab, so
| that a session's steps stay under one key for a whole test. Real Bridge answers
| with the tab it bound to either way — and a session that is told one must start
| naming it, or the browser's shared "last driven" pointer will drag its next batch
| onto whichever tab moved it last. That is what these two cover.
|
*/

test('a session names the tab Bridge told it about on the next batch', function (): void {
    fakeBridge([
        'bridge.test/external/v1/browsers' => Http::response(
            ['session' => 'bs_1', 'expires_at' => '2026-01-01T00:10:00+00:00'],
            201,
            ['X-Bridge-Api-Version' => '1'],
        ),
        'bridge.test/external/v1/browsers/bs_1/steps' => Http::response([
            'session' => 'bs_1',
            'steps' => [['index' => 0, 'action' => 'get_page_url', 'success' => true, 'exit_port' => 'success', 'output' => ['url' => 'https://example.com/'], 'error' => null]],
            'output' => [],
            'failed_at' => null,
            'target_id' => 'REAL-TAB-1',
        ], 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    $browser = bridge()->spawn();

    $browser->getPageUrl();   // first batch: nothing to name yet
    $browser->getPageUrl();   // second: names what it was told

    $batches = [];

    Http::assertSent(function (Request $request) use (&$batches): bool {
        if (str_ends_with($request->url(), '/steps')) {
            $batches[] = $request->data();
        }

        return true;
    });

    expect($batches)->toHaveCount(2)
        ->and($batches[0])->not->toHaveKey('target_id')
        ->and($batches[1]['target_id'])->toBe('REAL-TAB-1');
});

test('a refused batch leaves the session unpinned', function (): void {
    fakeBridge([
        'bridge.test/external/v1/browsers' => Http::response(
            ['session' => 'bs_2', 'expires_at' => '2026-01-01T00:10:00+00:00'],
            201,
            ['X-Bridge-Api-Version' => '1'],
        ),
        'bridge.test/external/v1/browsers/bs_2/steps' => Http::response([
            'session' => 'bs_2',
            'steps' => [['index' => 0, 'action' => 'get_page_url', 'success' => false, 'exit_port' => 'failed', 'output' => [], 'error' => 'This browser is busy with another batch.']],
            'output' => [],
            'failed_at' => 0,
            'target_id' => null,
        ], 200, ['X-Bridge-Api-Version' => '1']),
    ]);

    $browser = bridge()->spawn();

    // Nothing ran, so there is no tab to remember — pinning 'null' would be worse
    // than pinning nothing.
    expect(fn () => $browser->getPageUrl())
        ->toThrow(SystemsX\Bridge\Exceptions\StepFailedException::class, 'busy with another batch');
});
