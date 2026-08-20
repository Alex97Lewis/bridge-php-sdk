<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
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

/*
|--------------------------------------------------------------------------
| Sweeping many pages
|--------------------------------------------------------------------------
|
| scrapeAll() is the reason tabs are worth having for bulk work. A request per
| page spends most of its time on the request — auth, a lock, a websocket to
| Chrome and back — so sending the whole slice as one batch pays that once
| rather than once per page. Measured at roughly three times faster on
| twenty-odd pages, and more across several tabs.
|
*/

test('it reads many pages in one request', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();

    $pages = $browser->scrapeAll([
        'https://example.com/one',
        'https://example.com/two',
        'https://example.com/three',
    ]);

    expect($pages)->toHaveCount(3)
        ->and(array_keys($pages))->toBe([
            'https://example.com/one',
            'https://example.com/two',
            'https://example.com/three',
        ]);

    // The whole point: one batch, not three.
    expect($fake->batchCount($browser->token))->toBe(1);

    $fake->assertDroveOnTab($browser->token, 'default', ['scrape', 'scrape', 'scrape']);
});

test('it keys the pages by the url asked for', function (): void {
    Bridge::fake()
        ->scrapes(['title' => 'One'], 'https://example.com/one')
        ->scrapes(['title' => 'Two'], 'https://example.com/two');

    $pages = bridge()->spawn()->scrapeAll(['https://example.com/one', 'https://example.com/two']);

    expect($pages['https://example.com/one']->title)->toBe('One')
        ->and($pages['https://example.com/two']->title)->toBe('Two');
});

/**
 * The HTML is by far the largest field, and a bulk caller rarely wants it — fifty
 * pages of it is megabytes of JSON. So this one defaults the other way from scrape().
 */
test('it leaves the html out unless asked', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();
    $browser->scrapeAll(['https://example.com/one']);

    $fake->assertDrove($browser->token, 'scrape', fn (array $v): bool => $v['include_html'] === false);
});

test('it sends the html when asked for it', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();
    $browser->scrapeAll(['https://example.com/one'], includeHtml: true);

    $fake->assertDrove($browser->token, 'scrape', fn (array $v): bool => ! array_key_exists('include_html', $v));
});

test('it splits a long list into batches', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();

    $urls = array_map(fn (int $i): string => "https://example.com/{$i}", range(1, 10));

    expect($browser->scrapeAll($urls, perBatch: 4))->toHaveCount(10);

    // 4 + 4 + 2.
    expect($fake->batchCount($browser->token))->toBe(3);
});

test('it drops a duplicate url rather than fetching it twice', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();

    $pages = $browser->scrapeAll([
        'https://example.com/one',
        'https://example.com/one',
        'https://example.com/two',
    ]);

    expect($pages)->toHaveCount(2);
    $fake->assertDroveOnTab($browser->token, 'default', ['scrape', 'scrape']);
});

test('anything already queued runs before the sweep', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();

    $browser->navigate('https://provider.test/login');
    $browser->scrapeAll(['https://example.com/one']);

    $fake->assertDroveOnTab($browser->token, 'default', ['navigate', 'scrape']);

    // The queued navigate on its own, then the sweep.
    expect($fake->batchCount($browser->token))->toBe(2);
});

test('a sweep runs on the tab it was asked on', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'A page']);

    $browser = bridge()->spawn();
    $tab = $browser->onNewTab();

    $tab->scrapeAll(['https://example.com/one', 'https://example.com/two']);

    $fake->assertDroveOnTab($browser->token, 'tab_fake-1', ['scrape', 'scrape'])
        ->assertDroveOnTab($browser->token, 'default', ['open_tab']);
});

test('an empty list costs no requests', function (): void {
    $fake = Bridge::fake();

    $browser = bridge()->spawn();

    expect($browser->scrapeAll([]))->toBe([]);
    expect($fake->batchCount($browser->token))->toBe(0);
});

/**
 * Bridge stops a batch at its first failed step, which is right for a script and
 * wrong for a sweep: one dead link in a list should not cost the rest. The failure
 * carries every step's result and the index that failed, which is enough to keep
 * what loaded, drop what did not, and send the remainder.
 */
test('one page that will not load does not lose the others', function (): void {
    $fake = Bridge::fake()
        ->scrapes(['title' => 'A page'])
        ->failsStepTimes('scrape', 'net::ERR_NAME_NOT_RESOLVED', 1);

    $browser = bridge()->spawn();

    $pages = $browser->scrapeAll([
        'https://nope.invalid/',
        'https://example.com/two',
        'https://example.com/three',
    ]);

    // The dead one is simply absent; the rest came back.
    expect(array_keys($pages))->toBe(['https://example.com/two', 'https://example.com/three']);

    // The first batch died on the first url, and the remainder went as a second.
    expect($fake->batchCount($browser->token))->toBe(2);
});

/*
|--------------------------------------------------------------------------
| Opening a tab while the browser is busy
|--------------------------------------------------------------------------
*/

/**
 * Opening names no tab, so Bridge locks it against the session's own tab — and that
 * lock refuses rather than queues. Several workers asking for a tab at the same
 * moment is the first thing a caller fanning out does, so a busy refusal is waited
 * out rather than raised.
 */
test('it waits out a browser that is busy when asked for a tab', function (): void {
    Sleep::fake();

    $fake = Bridge::fake()->failsStepTimes('open_tab', 'This browser is busy with another batch.', 2);

    $tab = bridge()->spawn()->onNewTab();

    expect($tab->targetId)->toBe('tab_fake-1');

    Sleep::assertSlept(fn (): bool => true, 2);
    unset($fake);
});

test('it gives up on a browser that stays busy', function (): void {
    Sleep::fake();

    Bridge::fake()->failsStep('open_tab', 'This browser is busy with another batch.');

    expect(fn () => bridge()->spawn()->onNewTab())
        ->toThrow(SystemsX\Bridge\Exceptions\StepFailedException::class, 'busy with another batch');
});

/**
 * Only a busy browser is worth waiting for. The tab limit is a real answer and
 * retrying it would just spend four requests arriving at the same place.
 */
test('it does not wait out a refusal it cannot fix', function (): void {
    Sleep::fake();

    Bridge::fake()->failsStep('open_tab', 'This browser already has 10 tabs open, its limit of 10.');

    expect(fn () => bridge()->spawn()->onNewTab())
        ->toThrow(SystemsX\Bridge\Exceptions\StepFailedException::class, 'its limit of 10');

    Sleep::assertNeverSlept();
});
