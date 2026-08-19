<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SystemsX\Bridge\Bridge;
use SystemsX\Bridge\Data\ScrapeResult;
use SystemsX\Bridge\Exceptions\TransportException;

/*
|--------------------------------------------------------------------------
| Scraping a page
|--------------------------------------------------------------------------
|
| Two ways in, and the difference between them is the whole feature.
|
| bridge()->scrape($url) brings its own browser, so it can only reach a page that
| needs no login. $browser->...->scrape() reads the page a session is already on,
| which is what makes it work behind one.
|
| Neither polls. A scrape leaves no record on Bridge — no run, no hash, nothing
| stored — so the data comes back on the response, and the tests below pin that:
| nothing here ever calls runs/*.
|
*/

beforeEach(function (): void {
    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function scrapePayload(array $overrides = []): array
{
    return [
        'url' => 'https://example.com/article',
        'title' => 'An Article | Example',
        'description' => 'What the article is about.',
        'html' => '<html><body><article><h1>An Article</h1></article></body></html>',
        'markdown' => "# An Article\n\nThe body of the article.",
        'links' => [
            ['url' => 'https://example.com/next', 'text' => 'Next', 'internal' => true, 'rel' => null],
            ['url' => 'https://other.test/away', 'text' => 'Away', 'internal' => false, 'rel' => 'nofollow'],
        ],
        'wordCount' => 5,
        'truncated' => false,
        ...$overrides,
    ];
}

function fakeScrape(array $payload = []): void
{
    fakeBridge([
        'bridge.test/external/v1/playbooks/scrape' => Http::response(
            $payload === [] ? scrapePayload() : $payload,
            200,
            ['X-Bridge-Api-Version' => '1'],
        ),
    ]);
}

test('it scrapes a url and answers with the page', function (): void {
    fakeScrape();

    $page = bridge()->scrape('https://example.com/article');

    expect($page)->toBeInstanceOf(ScrapeResult::class)
        ->and($page->url)->toBe('https://example.com/article')
        ->and($page->title)->toBe('An Article | Example')
        ->and($page->description)->toBe('What the article is about.')
        ->and($page->markdown)->toContain('# An Article')
        ->and($page->wordCount)->toBe(5)
        ->and($page->isTruncated())->toBeFalse()
        ->and($page->links)->toHaveCount(2);
});

/**
 * One field on the wire. The appeal of the endpoint is that there is nothing else
 * to know — no provider, no credentials, no schema to satisfy first.
 */
test('it sends the url and nothing else', function (): void {
    fakeScrape();

    bridge()->scrape('https://example.com/article');

    Http::assertSent(function (Request $request): bool {
        if (! str_ends_with($request->url(), '/playbooks/scrape')) {
            return false;
        }

        return $request->data() === ['url' => 'https://example.com/article'];
    });
});

/**
 * A scrape never touches the manifest — there is no provider to validate against —
 * and never polls, because Bridge stored nothing for it to poll for. One request.
 */
test('it neither fetches the manifest nor polls for a result', function (): void {
    fakeScrape();

    bridge()->scrape('https://example.com/article');

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/manifest'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/runs/'));
});

test('it reads the links as urls and splits internal from external', function (): void {
    fakeScrape();

    $page = bridge()->scrape('https://example.com/article');

    expect($page->urls())->toBe(['https://example.com/next', 'https://other.test/away'])
        ->and($page->internalLinks())->toHaveCount(1)
        ->and($page->internalLinks()[0]['url'])->toBe('https://example.com/next');
});

/**
 * The scrape timeout, not the default request timeout: the whole page load happens
 * inside this one request, so a 30s default would give up on a slow page that was
 * going to answer.
 */
test('it allows a scrape longer than an ordinary request', function (): void {
    fakeScrape();

    bridge()->scrape('https://example.com/article');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/playbooks/scrape'));

    expect(config('bridge.timeout.scrape'))->toBeGreaterThan(config('bridge.timeout.default'));
});

test('a caller may override the timeout', function (): void {
    fakeScrape();

    bridge()->scrape('https://example.com/article', timeout: 5);

    Http::assertSentCount(1);
});

test('it reports a page it could not read', function (): void {
    fakeBridge([
        'bridge.test/external/v1/playbooks/scrape' => Http::response([
            'message' => 'Could not read that page.',
            'reason' => 'net::ERR_NAME_NOT_RESOLVED',
        ], 502, ['X-Bridge-Api-Version' => '1']),
    ]);

    expect(fn () => bridge()->scrape('https://nope.invalid/'))
        ->toThrow(TransportException::class);
});

/**
 * Defensive because the page is not ours. A response missing everything should
 * produce an empty result rather than a TypeError halfway through a caller's job.
 */
test('it survives a response with nothing in it', function (): void {
    fakeScrape(['url' => 'https://example.com/x']);

    $page = bridge()->scrape('https://example.com/x');

    expect($page->title)->toBe('')
        ->and($page->description)->toBeNull()
        ->and($page->markdown)->toBe('')
        ->and($page->links)->toBe([])
        ->and($page->wordCount)->toBe(0);
});

test('it drops a link with no usable url', function (): void {
    fakeScrape(scrapePayload(['links' => [
        ['text' => 'No href at all'],
        ['url' => '', 'text' => 'Empty'],
        ['url' => 'https://example.com/kept', 'text' => 'Kept'],
    ]]));

    expect(bridge()->scrape('https://example.com/article')->urls())
        ->toBe(['https://example.com/kept']);
});

/*
|--------------------------------------------------------------------------
| Scraping behind a login
|--------------------------------------------------------------------------
*/

/**
 * The reason ScrapeAction reads the current page when it is handed no URL.
 *
 * Everything queued before the scrape — the sign-in and the navigation — is sent
 * with it in one request, so the scrape runs against the page the login produced.
 * bridge()->scrape() cannot do this: it brings its own browser and would be handed
 * the sign-in form.
 */
test('it scrapes the page a session has already signed in to', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'Dashboard', 'markdown' => '# Dashboard']);

    $browser = bridge()->spawn();

    $page = $browser->navigate('https://provider.test/login')
        ->type('#username', 'agent')
        ->type('#password', 'secret')
        ->click('button[type=submit]')
        ->waitFor('.dashboard')
        ->navigate('https://provider.test/reports/42')
        ->scrape();

    expect($page->title)->toBe('Dashboard')
        ->and($page->markdown)->toBe('# Dashboard');

    $fake->assertDroveInOrder($browser->token, [
        'navigate', 'input', 'input', 'click', 'wait_for_element', 'navigate', 'scrape',
    ]);

    // One batch for the whole chain, not one request per step: the scrape is a
    // read, and a read flushes everything queued behind it.
    expect($fake->batchCount($browser->token))->toBe(1);
});

/**
 * The cross-process case: a stored session key, a fresh browser, no login.
 *
 * The restore goes before the navigation that carries it, and is one step: the
 * server's driver owns the rest of the ordering, including the localStorage half a
 * CDP browser cannot write until a page from that origin is open.
 */
test('it scrapes a restored session without signing in again', function (): void {
    $fake = Bridge::fake()->scrapes(['markdown' => '# Report 43']);

    $browser = bridge()->spawn();

    $page = $browser->restoreSession('ss_fake-key')
        ->navigate('https://provider.test/reports/43')
        ->scrape();

    expect($page->markdown)->toBe('# Report 43');

    $fake->assertDroveInOrder($browser->token, ['restore_session', 'navigate', 'scrape']);

    expect($fake->batchCount($browser->token))->toBe(1);
});

test('a session scrape may leave the html out', function (): void {
    $fake = Bridge::fake()->scrapes(['markdown' => '# Small']);

    $browser = bridge()->spawn();
    $browser->navigate('https://provider.test/page')->scrape(includeHtml: false);

    $fake->assertDrove($browser->token, 'scrape', fn (array $values): bool => $values['include_html'] === false);
});

test('a session scrape passes a max length through', function (): void {
    $fake = Bridge::fake()->scrapes(['markdown' => '# Capped']);

    $browser = bridge()->spawn();
    $browser->navigate('https://provider.test/page')->scrape(maxLength: 1024);

    $fake->assertDrove($browser->token, 'scrape', fn (array $values): bool => $values['max_length'] === 1024);
});

/*
|--------------------------------------------------------------------------
| Walking a site on one browser
|--------------------------------------------------------------------------
|
| Handed a URL, a session scrape goes there and reads it — one step, on the
| browser the session already holds. That is what makes following links out of a
| result cheap: bridge()->scrape() leases and destroys a browser per call, so
| walking ten pages that way is ten cold browsers.
|
*/

test('a session scrape goes to the url it is given', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'Article', 'markdown' => '# Article']);

    $browser = bridge()->spawn();
    $page = $browser->scrape('https://example.com/article');

    expect($page->title)->toBe('Article');

    // One step, not a navigate and then a scrape: the action owns the navigation
    // so that it can turn request blocking off first, which only takes effect on
    // the next load.
    $fake->assertDroveInOrder($browser->token, ['scrape']);
    $fake->assertDrove(
        $browser->token,
        'scrape',
        fn (array $values): bool => $values['url'] === 'https://example.com/article',
    );
});

test('it reads the current page when given no url', function (): void {
    $fake = Bridge::fake()->scrapes(['markdown' => '# Here']);

    $browser = bridge()->spawn();
    $browser->navigate('https://example.com/')->scrape();

    $fake->assertDrove($browser->token, 'scrape', fn (array $values): bool => ! array_key_exists('url', $values));
});

/**
 * The whole point of the parameter: take a link off one result and scrape it, on
 * the browser already in hand.
 */
test('it follows a link out of one scrape into the next on the same browser', function (): void {
    $fake = Bridge::fake()
        ->scrapes([
            'title' => 'Index',
            'markdown' => '# Index',
            'links' => [
                ['url' => 'https://example.com/one', 'text' => 'One', 'internal' => true, 'rel' => null],
            ],
        ], 'https://example.com/')
        ->scrapes(['title' => 'One', 'markdown' => '# One'], 'https://example.com/one');

    $browser = bridge()->spawn();

    $index = $browser->scrape('https://example.com/');
    $followed = $browser->scrape($index->urls()[0]);

    expect($index->title)->toBe('Index')
        ->and($followed->title)->toBe('One');

    // Two reads, so two batches — but one browser, and one lease.
    $spawns = array_filter(
        $fake->calls(),
        fn (array $call): bool => $call['method'] === 'POST' && $call['path'] === 'browsers',
    );

    expect($fake->batchCount($browser->token))->toBe(2)
        ->and($spawns)->toHaveCount(1);

    $fake->assertDroveInOrder($browser->token, ['scrape', 'scrape']);
});

/**
 * A URL on the scrape does not cost the queue: anything already waiting still goes
 * ahead of it, in the same request. So a restored session is still applied before
 * the page it is meant to authenticate is fetched.
 */
test('a queued restore still runs before a scrape that carries its own url', function (): void {
    $fake = Bridge::fake()->scrapes(['markdown' => '# Report 44']);

    $browser = bridge()->spawn();

    $page = $browser->restoreSession('ss_fake-key')->scrape('https://provider.test/reports/44');

    expect($page->markdown)->toBe('# Report 44');

    $fake->assertDroveInOrder($browser->token, ['restore_session', 'scrape']);

    expect($fake->batchCount($browser->token))->toBe(1);
});

test('the fake records what was scraped through the one-shot', function (): void {
    $fake = Bridge::fake()->scrapes(['title' => 'Home']);

    $fake->assertNothingScraped();

    expect(bridge()->scrape('https://example.com/')->title)->toBe('Home');

    $fake->assertScraped('https://example.com/');
});

test('the fake can refuse a scrape', function (): void {
    Bridge::fake()->failsScrape('Could not read that page.');

    expect(fn () => bridge()->scrape('https://example.com/'))
        ->toThrow(SystemsX\Bridge\Exceptions\BridgeException::class, 'Could not read that page.');
});
