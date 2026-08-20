# Bridge PHP SDK

Talk to [Bridge](https://github.com/systemsxteam/bridge-laravel-v2) from another
Laravel application: run a provider playbook, or drive a remote browser directly.

## Install

```bash
composer require systemsxteam/bridge-php-sdk
```

Not published yet? Point a path repository at a local Bridge checkout instead. The
package lives in that repository and is split out to its own, so this is the route
that works before the split repo exists — and it is what you want during development
anyway, because `symlink` makes edits to the SDK live with no `composer update`:

```bash
composer config repositories.bridge-sdk --json \
  '{"type":"path","url":"../bridge/packages/bridge-php-sdk","options":{"symlink":true}}'

composer require systemsxteam/bridge-php-sdk:@dev
```

A relative `url` works when the two projects sit side by side; use an absolute path
otherwise. Laravel discovers the service provider automatically — no `providers` entry
to add.

## Configure

Two variables are required. Without them the client throws on resolution and names the
one that is missing, rather than failing later as a connection error or a 401 that reads
like a revoked key:

```dotenv
BRIDGE_URL=https://bridge.example.com
BRIDGE_API_KEY=...
```

Mint the key in Bridge under **Settings → API keys**. It is shown once.

Bridge itself needs its queue workers running — `SpawnBrowser` and `CloseBrowser` are
queued jobs, so without a worker the browser pool never refills.

### Publishing the config

The defaults are sensible and most applications never need this. Publish when you want to
change a timeout, or read what the knobs are:

```bash
php artisan vendor:publish --tag=bridge-config
```

That writes `config/bridge.php`. Every value also has an environment variable, so you can
set one without publishing anything:

| Key | Variable | Default | What it is |
|---|---|---|---|
| `url` | `BRIDGE_URL` | — | Bridge's base URL, no trailing slash and no `/external/v1` — the client adds that. |
| `api_key` | `BRIDGE_API_KEY` | — | Sent as a bearer token. |
| `timeout.default` | `BRIDGE_TIMEOUT` | `30` | Seconds for an ordinary request. |
| `timeout.steps` | `BRIDGE_STEPS_TIMEOUT` | `180` | Seconds for a batch of browser steps. Much longer on purpose: one `waitFor()` can sit for 30 seconds inside Bridge's driver and a batch may hold several. Too low and the client gives up while the server is still driving, leaving the browser mid-batch. |
| `poll.interval` | `BRIDGE_POLL_INTERVAL` | `2` | Seconds between polls in `wait()`. |
| `poll.timeout` | `BRIDGE_POLL_TIMEOUT` | `300` | Seconds `wait()` waits before giving up. Keep it at or above Bridge's own 300s run timeout, or you abandon runs that were going to succeed. |
| `verify_manifest` | `BRIDGE_VERIFY_MANIFEST` | `false` | Fetch the manifest on boot and refuse a Bridge whose API version this package does not know. Worth enabling in CI; wasteful in production, where the version header on every response already catches a mismatch. |

If you talk to Bridge as more than one tenant, pass the key per call instead of
configuring it — `bridge($key)`. Note that `bridge(env('BRIDGE_API_KEY'))` is a trap
rather than a shortcut: `env()` returns `null` once `config:cache` has run, so it works
locally and authenticates as nobody in production.

### Checking it works

```bash
php artisan tinker --execute 'dd(bridge()->manifest()->apiVersion);'
```

`1` means the URL, the key and the version negotiation are all good. The two ways it
fails are worth recognising:

- `AuthenticationException: Invalid authentication.` — Bridge was reached and rejected the
  key. Wrong key, or one that has been deleted.
- `TransportException: Could not reach Bridge at [manifest]` — the key was never tried.
  Wrong `BRIDGE_URL`, or Bridge is not running.

## Running a playbook

```php
use SystemsX\Bridge\Data\BookingRequest;
use SystemsX\Bridge\Enums\PlaybookType;

$run = bridge()->runPlaybook('jet2', PlaybookType::Booking, new BookingRequest(
    bookingReference: '0123456789',
    username: '12345',
    password: '54321',
    fields: ['lastName' => 'Smith', 'dateOfBirth' => '1990-01-01'],
));

$booking = $run->wait();      // blocks until the run finishes

$booking->isComplete();       // bool
$booking->get('reference');   // dot access into the result
$booking->toArray();          // the whole result
```

`runPlaybook()` returns as soon as the run is queued, so a caller that would rather
not block can keep the hash and read it later:

```php
$hash = $run->hash;
$run->timeEstimate;                 // seconds, from this provider's own history

$booking = bridge()->run($hash);    // later, or from a queued job
```

A loose array works too, if that is what you are holding. Anything it does not
recognise is treated as a provider field:

```php
bridge()->runPlaybook('jet2', PlaybookType::Booking, [
    'bookingReference' => '0123456789',
    'username' => '12345',
    'password' => '54321',
    'lastName' => 'Smith',
]);
```

### Searching

```php
$schema = bridge()->schema('tui');   // what this provider can be searched for

$run = bridge()->runPlaybook('tui', PlaybookType::Search, [
    'search_type' => 'cruise',
    'departure' => 'Southampton',
    'destination' => 'Caribbean',
    'when' => '2026-10-01',
    'duration' => '7 nights',
    'adults' => 2,
    'bookingFields' => ['username' => '12345', 'password' => '54321'],
]);
```

Bridge validates `departure`, `destination` and `duration` against the schema and
names the valid options when it refuses, so fetch the schema first.

## Scraping a page

The one thing Bridge does that isn't about a provider, and the one that leaves no
record — no run is opened, nothing is stored, and there is no hash. So it blocks and
answers with the page:

```php
$page = bridge()->scrape('https://example.com/article');

$page->title;        // the page title
$page->markdown;     // the readable content, as a document
$page->html;         // the rendered DOM
$page->links;        // every link on the page, absolute and deduplicated
$page->urls();       // just the URLs
$page->internalLinks();
```

`markdown` is the *readable* content. Navigation, headers, footers, sidebars, cookie
banners and share widgets are stripped on Bridge's side, so what you get reads as a
document rather than as a page. Bridge uses Mozilla's Readability algorithm for this,
falling back to a cleaned `<body>` on a page that isn't an article — a dashboard, a
search results page — which is the common case behind a login.

`html` is the largest field by an order of magnitude. Leave it out when you don't need
it:

```php
$page = $browser->scrape($url, includeHtml: false);
```

### Following links on one browser

`bridge()->scrape()` leases a browser, uses it once and destroys it, so walking ten
pages that way is ten cold browser starts. To follow links out of a result, spawn a
browser once and scrape from it — the same `scrape()`, on the browser you already
hold:

```php
$browser = bridge()->spawn();

try {
    $index = $browser->scrape('https://example.com/');

    foreach ($index->urls() as $url) {
        $page = $browser->scrape($url);

        // ... do something with $page->markdown ...
    }
} finally {
    $browser->close();
}
```

Each `scrape($url)` is a single step: it navigates and reads in one action, on the one
lease. Use `$index->internalLinks()` rather than `urls()` to stay on the same host.

### Scraping behind a login

`bridge()->scrape()` brings its own browser, so it can only reach a page that needs no
login — point it at a page behind one and it arrives at the sign-in form.

To scrape a page you have to sign in for, drive a browser and scrape the page it's
already on:

```php
$browser = bridge()->spawn();

try {
    $browser->navigate('https://provider.test/login')
        ->type('#username', $username)
        ->type('#password', $password)
        ->click('button[type=submit]')
        ->waitFor('.dashboard');

    $page = $browser->scrape('https://provider.test/reports/42');
} finally {
    $browser?->close();
}
```

`scrape()` is a read, so it flushes: the whole chain above is **one** request, and the
scrape runs against the page the login produced. Call `$browser->scrape()` with no URL
to read whatever page the browser is already on, which is what you want when the
sign-in itself landed you there.

### Signing in once and scraping later

Store the session and hold the *key*, not the browser. A browser left open counts
against your allowance and gets reaped once it's been idle for its TTL — ten minutes by
default — but a stored session outlives it:

```php
// once
$browser = bridge()->spawn();
$browser->navigate($loginUrl)->type('#username', $u)->type('#password', $p)->click('#in');
$key = $browser->storeSession();
$browser->close();

// as often as you like afterwards, on a fresh browser, with no login
$browser = bridge()->spawn();

try {
    $page = $browser->restoreSession($key)->scrape($url);
} finally {
    $browser->close();
}
```

Holding the browser open instead is the obvious approach and the wrong one: it blocks
your next `spawn()` under the default allowance of one session per key, and the reaper
takes it anyway.

## Driving a browser

For work that doesn't justify a playbook. Mutating calls chain; a read sends
everything queued so far in one request.

```php
$browser = bridge()->spawn();

$browser->navigate($url)
    ->type('input[name="username"]', 'username')
    ->type('input[name="password"]', 'password')
    ->click('button[name="submit"]')
    ->wait(1500);                       // nothing sent yet

if ($browser->canSeeText('Username / Password incorrect')) {
    $browser->type('input[name="password"]', 'p4ssword')
        ->click('button[name="submit"]')
        ->wait(1500);
}

$data = $browser->click('a[href="mybooking"]')->collect();

$browser->close();
```

**Chainable:** `navigate`, `type`, `click`, `wait`, `waitFor`, `waitUntil`,
`restoreSession`.

**Reads** (each one flushes the queue): `canSeeText`, `getPageUrl`,
`getPageContent`, `getText`, `collect`, `script`, `scrape`, `scrapeAll`, `screenshot`.

**Lifecycle:** `spawn`, `reconnect`, `onNewTab`, `storeSession`, `close`, `flush`,
`eager`.

### Tabs

`onNewTab()` opens a tab on the browser you already hold. Anything chained on what it
returns runs on that tab, and the session carries on wherever it was:

```php
$browser = bridge()->spawn();

try {
    $index = $browser->scrape('https://example.com/');

    $tab = $browser->onNewTab();
    $page = $tab->scrape($index->urls()[0]);
    $tab->close();
} finally {
    $browser->close();
}
```

A tab has the same vocabulary as the session — everything in the two lists above except
the session-level lifecycle — and batches the same way, so a chain plus a read is still
one request.

`$tab->close()` closes the tab and leaves the browser running. `$browser->close()` takes
the browser and every tab on it, so there's no need to close tabs first.

Unlike the chainable methods, `onNewTab()` sends immediately: the tab's id has to exist
before anything can be addressed to it. That id is also what lets tabs run *at the same
time* — Bridge locks a batch against the tab it names, so batches on different tabs don't
wait for each other, where two batches on one tab still refuse to interleave. Driving
several tabs concurrently therefore means a request per tab, from separate processes or a
pool; how many actually overlap is set by Bridge's own web-server concurrency, not by how
many tabs you opened.

Tabs are capped per browser — `max_tabs_per_session` in the manifest, ten by default.
Each one is a live page holding its own DOM in the browser process, so close them as you
finish with them rather than opening one per URL and leaving them.

### Sweeping many pages fast

A request per page spends most of its time on the request rather than the page: every
batch authenticates, takes a lock, opens a websocket to Chrome and closes it again.
Measured against gov.uk, that overhead is about 0.45s on top of 0.15s of actual page
load — so a loop of `scrape()` calls is roughly 75% waiting.

`scrapeAll()` sends the whole list as one batch, paying that once:

```php
$browser = bridge()->spawn();

try {
    $index = $browser->scrape('https://www.gov.uk/foreign-travel-advice');

    $pages = $browser->scrapeAll($index->urls());

    foreach ($pages as $url => $page) {
        echo $page->title, ' ', mb_strlen($page->markdown), PHP_EOL;
    }
} finally {
    $browser->close();
}
```

Faster again across tabs, because batches on different tabs no longer wait for each
other. Open the tabs **before** fanning out — from one process, where nothing
contends — then give each worker a tab and a slice:

```php
use Illuminate\Support\Facades\Concurrency;

$browser = bridge()->spawn();

try {
    $urls = $browser->scrape('https://www.gov.uk/foreign-travel-advice')->urls();

    $tabs = collect(range(1, 4))->map(fn () => $browser->onNewTab());

    $pages = array_merge(...Concurrency::run(
        $tabs->zip(collect($urls)->split(4))
            ->map(fn ($pair) => fn () => $pair[0]->scrapeAll($pair[1]->values()->all()))
            ->all(),
    ));
} finally {
    $browser->close();
}
```

Measured on 24 gov.uk pages: 2.1s per page opening a tab per link, 0.62s per page with
a `scrape()` each, **0.23s** with one `scrapeAll()`, **0.14s** across four tabs.

Three things worth knowing:

- **Pages are keyed by the URL you asked for, and one that would not load is simply
  absent** rather than throwing — one dead link in fifty should not cost the other
  forty-nine. Compare `array_keys()` against what you asked for to see what did not
  answer.
- **`includeHtml` defaults to `false`** here, unlike `scrape()`. The HTML is by far the
  largest field and fifty pages of it is megabytes of JSON.
- **How many workers is set by Bridge's web-server concurrency, not by your tab count.**
  Bridge is PHP-FPM, so past its worker count the extra requests queue. Four is a
  sensible starting point; more tabs than workers buys nothing.

**Tabs need Bridge's Chromium driver.** A tab has to outlive the request that opened it,
and Bridge's Playwright driver opens a fresh browser context per request and drops it
again at the end — so an id it handed back would already be meaningless. `onNewTab()`
refuses there rather than returning one, with a message saying so. Check Bridge's
`default_driver` setting if you meet it.

Nothing closes a browser for you — unlike a playbook, which discards its own. A
browser left open holds a lease no playbook can borrow until Bridge reaps it for being
idle, and it counts against your key's allowance in the meantime.

**So close in a `finally`.** A chain that throws part-way leaves its session open, and
with the default allowance of one browser per key that blocks your next `spawn()` until
the reaper takes it — up to ten minutes later:

```php
$browser = null;

try {
    $browser = bridge()->spawn();

    $browser->navigate($url)->click('#go');
    $data = $browser->collect();
} finally {
    $browser?->close();
}
```

Getting this wrong raises `TooManySessionsException` on the next spawn.

### Why it batches

Five chained calls cost one request, not five. Beyond latency, Bridge builds a fresh
execution context per request, so collected data could not carry between steps that
arrived separately — and each step would pay its own cache lock, socket connect and
websocket handshake.

The cost is that a failure surfaces when the queue drains rather than at the call
that caused it. `StepFailedException` carries the action, its index, Bridge's reason,
and the file and line that queued it:

```
Bridge step 2 [click] failed at /app/Jobs/CheckBooking.php:44: Element not found: #go
```

Use `->eager()` to send each step as it is queued while debugging.

### Sessions

`storeSession()` captures the signed-in state and returns an opaque key. The cookies
stay on Bridge, encrypted — your application never holds a live provider session.

```php
$key = $browser->storeSession();

$fresh = bridge()->spawn();

$url = $fresh->restoreSession($key)
    ->navigate($loginUrl)
    ->getPageUrl();          // redirected away from the login page
```

Call `restoreSession()` before the `navigate()` that should carry the session —
cookies set after the request has gone out are cookies that request did not carry.
It is one step. It used to be two, either side of the navigate, because one of the
server's browser drivers cannot write localStorage until a page from the session's
own origin is open; each driver now holds that half of the restore back until it
can complete it, so callers no longer pay for it.

### Reconnecting

The token *is* the connection state — nothing about the underlying process is
exposed — so picking a session up again costs no request:

```php
$token = $browser->token;                   // store it anywhere

$browser = bridge()->reconnect($token);     // no HTTP call
bridge()->isOpen($token);                   // one call, if you want to check first
```

A reaped session raises `SessionExpiredException`, which is recoverable: spawn
another.

## Errors

Everything derives from `SystemsX\Bridge\Exceptions\BridgeException`.

| Exception | When |
|---|---|
| `ValidationException` | Bridge refused the payload, or this package did before sending it. `->errors` is field-keyed. |
| `AuthenticationException` | The key is missing, unknown, or not allowed to do this. |
| `RunTimeoutException` | `wait()` gave up. The run is still going — `->hash` is on the exception. |
| `StepFailedException` | A browser step failed. Carries `->action`, `->index`, `->reason` and the origin. |
| `SessionExpiredException` | The browser session was closed or reaped. Spawn another. |
| `TooManySessionsException` | Your key already holds its allowance of browsers. Usually a chain that threw without closing. |
| `TransportException` | Bridge could not be reached, or failed. |
| `ApiVersionMismatchException` | Bridge is newer than this package. Upgrade. |

## Why it polls instead of blocking on Bridge

Bridge can hold a request open until a run finishes (`wait_live`), but it runs on
Octane with a bounded worker count — a few waiting callers occupy workers doing
nothing but sleeping. `wait()` polls from this side instead, so the waiting costs
the caller. Tune it with `bridge.poll.interval` and `bridge.poll.timeout`.

## Client-side validation

`runPlaybook()` checks a booking against Bridge's manifest before sending it, so a
missing provider field is a named error rather than a run Bridge opens and then
hard-fails. The requirement comes from Bridge, not from a copy kept here, so a
provider gaining a required field needs no release of this package.

Opt out per call with `validate: false`.

## Testing your own code

`Bridge::fake()` swaps the transport, so your tests need neither a running Bridge
nor a real Chrome:

```php
use SystemsX\Bridge\Bridge;

$bridge = Bridge::fake()->completes('jet2', ['reference' => '12345678']);

// ... code under test ...

$bridge->assertRanPlaybook('jet2', PlaybookType::Booking);
```

The client itself stays real, so what you assert on is the payload that would
actually have gone over the wire — not a stub's idea of it.

```php
Bridge::fake()
    ->completes('tui', ['reference' => 'ABC'])   // a run that succeeds
    ->fails('msc', 'Login details are incorrect.') // one that fails
    ->requires('jet2', ['lastName'])             // so the refusal branch is testable
    ->withSchema('tui', [...]);                  // what schema() answers

$bridge->assertRanPlaybook('tui', PlaybookType::Booking, fn (array $payload) => ...);
$bridge->assertRanPlaybookTimes('tui', PlaybookType::Booking, 2);
$bridge->assertNothingRan();
$bridge->hashFor('tui');
```

A faked provider declares no required fields by default, so validation checks only
the reference and credentials. Use `requires()` when you want to cover the branch
where the package refuses a booking before sending it.

Browser sessions are faked too:

```php
$bridge = Bridge::fake()
    ->answers('can_see_text', ['seen' => true])   // what a read returns
    ->answers('get_page_url', ['url' => 'https://provider.test/account'])
    ->failsStep('click', 'Element not found')     // and what a failure looks like
    ->expiresSessions();                          // as if Bridge reaped them

$bridge->assertDrove($token, 'input', fn (array $values) => $values['value'] === 'hello');
$bridge->assertDroveInOrder($token, ['navigate', 'input', 'click']);
$bridge->assertSessionClosed($token);
$bridge->batchCount($token);      // requests spent — asserts the chain actually batched
```

### Faking a scrape

```php
$fake = Bridge::fake()->scrapes(['title' => 'Dashboard', 'markdown' => '# Dashboard']);

$page = bridge()->scrape('https://example.com/');

$fake->assertScraped('https://example.com/');
```

`scrapes()` scripts both ways in, so a test does not have to know whether the code under
test uses `bridge()->scrape()` or `$browser->scrape()`. Pass a URL to script one page
only — which is what a test that walks links wants, so each hop answers with its own
page:

```php
$fake = Bridge::fake()
    ->scrapes(['title' => 'Index', 'links' => [['url' => 'https://example.com/one']]], 'https://example.com/')
    ->scrapes(['title' => 'One'], 'https://example.com/one');
```

`assertScraped($url)` covers a session scrape too, as long as it was given a URL. One
driven on the page a session already sat on has no URL to record, so assert it as the
step it is — `assertDrove($token, 'scrape')`. `failsScrape()` covers the unreadable
page.

## Development

This package lives at `packages/bridge-php-sdk` in the Bridge repository and is
published outward by a subtree split. Bridge installs it through a symlinked
Composer path repository, so editing it is live there with no `composer update`.

Composer does not install a path dependency's `require-dev`, so the package needs
its own install:

```bash
cd packages/bridge-php-sdk
composer install
vendor/bin/pest
```

The contract between the two is enforced from the Bridge side — see
`tests/Fixtures/README.md`.
