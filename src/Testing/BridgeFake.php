<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Testing;

use PHPUnit\Framework\Assert;
use SystemsX\Bridge\Data\Manifest;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Exceptions\SessionExpiredException;
use SystemsX\Bridge\Http\Retry;
use SystemsX\Bridge\Http\Transport;

/**
 * A Bridge that answers without a Bridge.
 *
 * Stands in for the transport rather than for the client, deliberately: the real
 * Bridge, BookingRequest and PendingRun still run, so a consuming application's
 * tests exercise the payload this package would actually have sent instead of
 * trusting a stub to have built it the same way. Only the wire is faked.
 *
 *     $bridge = Bridge::fake()->completes('jet2', ['reference' => '12345678']);
 *
 *     // ... code under test ...
 *
 *     $bridge->assertRanPlaybook('jet2', PlaybookType::Booking);
 */
final class BridgeFake implements Transport
{
    /**
     * Where steps that named no tab are filed.
     *
     * A session does not know which tab it spawned with until Bridge tells it, and
     * this fake deliberately does not tell it — see runSteps() — so a session's steps
     * stay under this key for the whole of a test.
     */
    private const string DEFAULT_TAB = 'default';

    /**
     * Every call made, in order.
     *
     * @var list<array{method: string, path: string, payload: array<string, mixed>, timeout: int|null}>
     */
    private array $calls = [];

    /** @var array<string, mixed> */
    private array $manifest;

    /**
     * Scripted run results, keyed by provider shortname. A run for a provider with
     * no script completes with an empty result.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $results = [];

    /**
     * Search schemas, keyed by provider shortname.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $schemas = [];

    /** @var array<string, string> Provider shortname to the hash its run was given. */
    private array $hashes = [];

    private int $runCounter = 0;

    private int $sessionCounter = 0;

    /**
     * Steps recorded per session token and then per tab, flattened across batches, so
     * a test can assert on a whole chain rather than on which batch a step landed in.
     *
     * Tabs are a second level rather than a field on each step so that a test which
     * cares about one tab can read just that tab, while one that does not — every test
     * written before tabs existed — still reads the lot in order. The key for steps
     * that named no tab is self::DEFAULT_TAB.
     *
     * @var array<string, array<string, list<array{action: string, values: array<string, mixed>}>>>
     */
    private array $steps = [];

    private int $tabCounter = 0;

    /**
     * Tabs closed with close_tab, in order.
     *
     * @var list<string>
     */
    private array $closedTabs = [];

    /**
     * Scripted step answers for one tab, keyed by tab and then action, taking
     * precedence over the any-tab answers in $stepOutput.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $tabStepOutput = [];

    /**
     * Scripted answers for reading steps, keyed by action type.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $stepOutput = [];

    /** @var list<string> Tokens whose sessions have been closed. */
    private array $closed = [];

    private ?string $expiredToken = null;

    /**
     * Action types scripted to fail, and why.
     *
     * @var array<string, string>
     */
    private array $failingSteps = [];

    /**
     * How many more times a scripted failure applies, for the ones set with
     * failsStepTimes(). Absent means it fails every time.
     *
     * @var array<string, int>
     */
    private array $failingStepBudget = [];

    /**
     * Pages scripted for a scrape, keyed by URL. The '*' key answers any URL.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $scrapes = [];

    /** Scripted reason a scrape refuses, if any. */
    private ?string $failingScrape = null;

    /**
     * URLs a scrape was called with, in order — the one-shot's, and a session
     * scrape's when it carried one.
     *
     * @var list<string>
     */
    private array $scraped = [];

    public function __construct()
    {
        // No providers by default, so client-side validation checks only the
        // reference and credentials. A test that cares about a provider's required
        // fields declares them with requires().
        $this->manifest = [
            'api_version' => 1,
            'playbooks' => [
                'booking' => [],
                'schema' => [],
                'search' => [],
            ],
            'providers' => [],
            'limits' => ['run_timeout_seconds' => 300, 'browser_pool_size' => 3],
        ];
    }

    /**
     * Script a run that succeeds with this result.
     *
     * @param  array<string, mixed>  $result
     */
    public function completes(string $provider, array $result = []): self
    {
        $this->results[$provider] = [
            'status' => 'complete',
            'result' => $result,
            'error' => null,
            'fatal' => false,
        ];

        return $this;
    }

    /**
     * Script a run that fails the way a provider refusal does.
     */
    public function fails(string $provider, string $error = 'The run failed.', bool $fatal = false): self
    {
        $this->results[$provider] = [
            'status' => 'failed',
            'result' => [],
            'error' => $error,
            'fatal' => $fatal,
        ];

        return $this;
    }

    /**
     * Declare that a provider requires these extra booking fields, so a test can
     * cover the branch where this package refuses a booking before sending it.
     *
     * @param  list<string>  $fields
     */
    public function requires(string $provider, array $fields): self
    {
        $bookingFields = [];

        foreach ($fields as $field) {
            $bookingFields[$field] = ['required' => true];
        }

        /** @var array<string, mixed> $providers */
        $providers = $this->manifest['providers'];
        $providers[$provider] = [
            'playbooks' => ['booking'],
            'booking_fields' => $bookingFields,
        ];

        $this->manifest['providers'] = $providers;

        return $this;
    }

    /**
     * What a reading step answers with.
     *
     *     $bridge->answers('can_see_text', ['seen' => true]);
     *     $bridge->answers('get_page_url', ['url' => 'https://provider.test/account']);
     *
     * @param  array<string, mixed>  $output
     */
    public function answers(string $action, array $output, ?string $tab = null): self
    {
        if ($tab === null) {
            $this->stepOutput[$action] = $output;

            return $this;
        }

        $this->tabStepOutput[$tab][$action] = $output;

        return $this;
    }

    /**
     * Script a step to fail, so a test can cover what a caller sees when a selector is
     * not there.
     */
    public function failsStep(string $action, string $reason = 'Element not found.'): self
    {
        $this->failingSteps[$action] = $reason;

        return $this;
    }

    /**
     * Fail a step the first few times it is driven, then let it through.
     *
     * For the retrying paths — onNewTab() waits out a browser that is momentarily
     * busy — where failing forever and never failing both prove the wrong thing.
     */
    public function failsStepTimes(string $action, string $reason, int $times): self
    {
        $this->failingSteps[$action] = $reason;
        $this->failingStepBudget[$action] = $times;

        return $this;
    }

    /**
     * Script the page a scrape answers with.
     *
     * Covers both ways in, because a consumer should not have to know which one
     * it is exercising: bridge()->scrape($url), and $browser->...->scrape() as a
     * step on a session.
     *
     *     Bridge::fake()->scrapes(['title' => 'Hello', 'markdown' => '# Hello']);
     *
     * @param  array<string, mixed>  $page
     * @param  string|null  $url  Script one URL only. Null answers any.
     */
    public function scrapes(array $page, ?string $url = null): self
    {
        $this->scrapes[$url ?? '*'] = $page;

        // The step path reads from the same script, so a session scrape answers
        // with the page too rather than an empty result.
        return $this->answers('scrape', $page);
    }

    /**
     * Script a scrape that refuses, for a test covering an unreadable page.
     */
    public function failsScrape(string $reason = 'Could not read that page.'): self
    {
        $this->failingScrape = $reason;

        return $this;
    }

    /**
     * Treat the next session as already reaped, so a test can cover the branch where a
     * caller comes back to a browser Bridge has taken away.
     */
    public function expiresSessions(): self
    {
        $this->expiredToken = '*';

        return $this;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function withSchema(string $provider, array $schema): self
    {
        $this->schemas[$provider] = $schema;

        return $this;
    }

    /**
     * Replace the whole manifest, for a test that wants to pin an exact one.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function withManifest(array $manifest): self
    {
        $this->manifest = $manifest;

        return $this;
    }

    /*
    |--------------------------------------------------------------------------
    | Assertions
    |--------------------------------------------------------------------------
    */

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $callback  Given the payload as sent.
     */
    public function assertRanPlaybook(string $provider, PlaybookType $playbookType, ?callable $callback = null): self
    {
        $path = $playbookType === PlaybookType::Booking ? 'playbooks/booking' : 'playbooks/search';
        $matching = [];

        foreach ($this->calls as $call) {
            if ($call['path'] === $path && ($call['payload']['type'] ?? null) === $provider) {
                $matching[] = $call['payload'];
            }
        }

        Assert::assertNotEmpty(
            $matching,
            "No [{$playbookType->value}] playbook was run for [{$provider}]. ".$this->describeCalls(),
        );

        if ($callback !== null) {
            $passed = array_filter($matching, static fn (array $payload): bool => $callback($payload) === true);

            Assert::assertNotEmpty(
                $passed,
                "A [{$playbookType->value}] run for [{$provider}] was made, but none matched the given check.",
            );
        }

        return $this;
    }

    public function assertRanPlaybookTimes(string $provider, PlaybookType $playbookType, int $times): self
    {
        $path = $playbookType === PlaybookType::Booking ? 'playbooks/booking' : 'playbooks/search';

        $count = count(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === $path
                && ($call['payload']['type'] ?? null) === $provider,
        ));

        Assert::assertSame(
            $times,
            $count,
            "Expected [{$provider}] to run its [{$playbookType->value}] playbook {$times} time(s), but it ran {$count} time(s).",
        );

        return $this;
    }

    public function assertNothingRan(): self
    {
        $runs = array_filter($this->calls, static fn (array $call): bool => str_starts_with($call['path'], 'playbooks/'));

        Assert::assertEmpty($runs, 'Expected no playbook to run. '.$this->describeCalls());

        return $this;
    }

    /**
     * Every step driven on a session, in order, across all batches.
     *
     * @param  string|null  $tab  One tab's steps, or null for every tab's in the
     *                            order they were driven — which is what a test that
     *                            never opened a tab wants, and gets by default.
     * @return list<array{action: string, values: array<string, mixed>}>
     */
    public function stepsFor(string $token, ?string $tab = null): array
    {
        $tabs = $this->steps[$token] ?? [];

        if ($tab !== null) {
            return $tabs[$tab] ?? [];
        }

        return array_merge(...array_values($tabs)) ?: [];
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $callback  Given the step's values.
     */
    public function assertDrove(string $token, string $action, ?callable $callback = null): self
    {
        $matching = array_values(array_filter(
            $this->stepsFor($token),
            static fn (array $step): bool => $step['action'] === $action,
        ));

        Assert::assertNotEmpty($matching, "No [{$action}] step was driven on that session. ".$this->describeSteps($token));

        if ($callback !== null) {
            $passed = array_filter($matching, static fn (array $step): bool => $callback($step['values']) === true);

            Assert::assertNotEmpty($passed, "A [{$action}] step was driven, but none matched the given check.");
        }

        return $this;
    }

    /**
     * The steps driven, in order, as action names — for asserting a whole chain at once.
     *
     * Across every tab. Use assertDroveOnTab() to assert one tab's chain on its own,
     * which is what a test driving two tabs at once wants: this one would depend on
     * the order the batches happened to arrive in.
     *
     * @param  list<string>  $actions
     */
    public function assertDroveInOrder(string $token, array $actions): self
    {
        Assert::assertSame(
            $actions,
            array_map(static fn (array $step): string => $step['action'], $this->stepsFor($token)),
        );

        return $this;
    }

    /**
     * One tab's chain, in order.
     *
     * @param  string  $tab  The id onNewTab() handed back, i.e. $tab->targetId.
     * @param  list<string>  $actions
     */
    public function assertDroveOnTab(string $token, string $tab, array $actions): self
    {
        Assert::assertSame(
            $actions,
            array_map(static fn (array $step): string => $step['action'], $this->stepsFor($token, $tab)),
            "Tab [{$tab}] did not drive those steps in that order."
        );

        return $this;
    }

    /**
     * Assert a tab was closed with close_tab.
     *
     * Distinct from assertSessionClosed(), which is the whole browser going. A tab
     * that ended because its browser did is not closed as far as this is concerned —
     * nothing asked for it.
     */
    public function assertTabClosed(string $tab): self
    {
        Assert::assertContains(
            $tab,
            $this->closedTabs,
            "Tab [{$tab}] was not closed. Closed: ".(implode(', ', $this->closedTabs) ?: 'none').'.'
        );

        return $this;
    }

    public function assertTabNotClosed(string $tab): self
    {
        Assert::assertNotContains($tab, $this->closedTabs, "Tab [{$tab}] was closed.");

        return $this;
    }

    /**
     * Assert a page was scraped, either way in.
     *
     * A session scrape is recorded here too when it was given a URL. One driven on
     * the page a session already sat on has no URL to record, so assert that with
     * assertDrove($token, 'scrape').
     */
    public function assertScraped(?string $url = null): self
    {
        if ($url === null) {
            Assert::assertNotEmpty($this->scraped, 'No page was scraped.');

            return $this;
        }

        Assert::assertContains(
            $url,
            $this->scraped,
            "[{$url}] was not scraped. Scraped: ".(implode(', ', $this->scraped) ?: 'nothing'),
        );

        return $this;
    }

    public function assertNothingScraped(): self
    {
        Assert::assertEmpty($this->scraped, 'A page was scraped: '.implode(', ', $this->scraped));

        return $this;
    }

    public function assertSessionClosed(string $token): self
    {
        Assert::assertContains($token, $this->closed, 'That browser session was never closed.');

        return $this;
    }

    public function assertSessionNotClosed(string $token): self
    {
        Assert::assertNotContains($token, $this->closed, 'That browser session was closed.');

        return $this;
    }

    /**
     * How many requests were spent driving a session.
     *
     * What proves batching: a chain of five mutators and one read is one request, not
     * six. A test asserting the behaviour without this passes just as well against an
     * implementation that sends each step separately.
     */
    public function batchCount(string $token): int
    {
        return count(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === "browsers/{$token}/steps",
        ));
    }

    /**
     * The hash a provider's run was given, for a test that needs to read it back.
     */
    public function hashFor(string $provider): ?string
    {
        return $this->hashes[$provider] ?? null;
    }

    /**
     * @return list<array{method: string, path: string, payload: array<string, mixed>, timeout: int|null}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * The timeout the last request to a path was given.
     */
    public function timeoutFor(string $path): ?int
    {
        foreach (array_reverse($this->calls) as $call) {
            if ($call['path'] === $path) {
                return $call['timeout'];
            }
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], Retry $retry = Retry::Safe): array
    {
        $this->calls[] = ['method' => 'GET', 'path' => $path, 'payload' => $query, 'timeout' => null];

        if ($path === 'manifest') {
            return $this->manifest;
        }

        if (str_starts_with($path, 'runs/')) {
            return $this->runResponse(mb_substr($path, mb_strlen('runs/')));
        }

        if (preg_match('#^browsers/([^/]+)$#', $path, $matches) === 1) {
            $token = $matches[1];

            if ($this->isExpired($token)) {
                throw new SessionExpiredException('That browser session has closed.');
            }

            return [
                'session' => $token,
                'open' => true,
                'expires_at' => '2026-01-01T00:10:00+00:00',
                'last_used_at' => '2026-01-01T00:00:00+00:00',
            ];
        }

        if (preg_match('#^providers/(.+)/schema$#', $path, $matches) === 1) {
            $provider = $matches[1];

            return [
                'provider' => $provider,
                'schema' => $this->schemas[$provider] ?? [],
            ];
        }

        throw new BridgeException("BridgeFake has no answer for GET [{$path}].");
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], Retry $retry = Retry::Never, ?int $timeout = null): array
    {
        // The timeout is recorded because it is a correctness property, not a
        // preference: a batch given the ordinary request timeout has the client giving up
        // while the server is still driving the browser.
        $this->calls[] = ['method' => 'POST', 'path' => $path, 'payload' => $payload, 'timeout' => $timeout];

        if ($path === 'browsers') {
            $token = sprintf('bs_fake-%d', ++$this->sessionCounter);
            $this->steps[$token] = [self::DEFAULT_TAB => []];

            return ['session' => $token, 'expires_at' => '2026-01-01T00:10:00+00:00'];
        }

        if (preg_match('#^browsers/([^/]+)/steps$#', $path, $matches) === 1) {
            return $this->runSteps($matches[1], $payload);
        }

        if (preg_match('#^browsers/([^/]+)/sessions$#', $path, $matches) === 1) {
            if ($this->isExpired($matches[1])) {
                throw new SessionExpiredException('That browser session has closed.');
            }

            return [
                'key' => sprintf('ss_fake-%s', $matches[1]),
                'url' => 'https://provider.test/account',
                'expires_at' => '2026-01-01T01:00:00+00:00',
                'cookies' => 1,
            ];
        }

        if ($path === 'playbooks/scrape') {
            $url = is_string($payload['url'] ?? null) ? $payload['url'] : '';

            $this->scraped[] = $url;

            if ($this->failingScrape !== null) {
                throw new BridgeException($this->failingScrape);
            }

            // The data itself, not the {hash, status} envelope the run endpoints
            // answer with. A scrape stores nothing, so there is no hash to give.
            return [
                'url' => $url,
                'title' => '',
                'description' => null,
                'html' => '',
                'markdown' => '',
                'links' => [],
                'wordCount' => 0,
                'truncated' => false,
                ...($this->scrapes[$url] ?? $this->scrapes['*'] ?? []),
            ];
        }

        if ($path === 'playbooks/booking' || $path === 'playbooks/search') {
            $provider = is_string($payload['type'] ?? null) ? $payload['type'] : 'unknown';
            $hash = sprintf('fake-%s-%d', $provider, ++$this->runCounter);

            $this->hashes[$provider] = $hash;

            return ['hash' => $hash, 'status' => 'awaiting', 'time_estimate' => null];
        }

        throw new BridgeException("BridgeFake has no answer for POST [{$path}].");
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path, Retry $retry = Retry::Safe): array
    {
        $this->calls[] = ['method' => 'DELETE', 'path' => $path, 'payload' => [], 'timeout' => null];

        if (preg_match('#^browsers/([^/]+)$#', $path, $matches) === 1) {
            $this->closed[] = $matches[1];
        }

        return ['closed' => true];
    }

    /**
     * What a step answers with.
     *
     * Only `scrape` reads its values, and only because it may carry the URL it is
     * being sent to. A test walking links wants each hop to answer with its own
     * page, the way the real thing does — otherwise every scrape in the session
     * returns whichever page was scripted last, and a test that follows a link
     * passes while asserting nothing.
     *
     * The URL is recorded here too, so assertScraped() covers a scrape driven on a
     * session as well as the one-shot.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function stepOutputFor(string $action, array $values, string $tab): array
    {
        // A tab has to be minted here rather than scripted: onNewTab() cannot hand
        // back a handle without an id, so a test that never mentions tabs still
        // needs this to answer with one.
        if ($action === 'open_tab') {
            return ['target_id' => sprintf('tab_fake-%d', ++$this->tabCounter)];
        }

        if ($action === 'close_tab') {
            $closed = is_string($values['target_id'] ?? null) && $values['target_id'] !== ''
                ? $values['target_id']
                : $tab;

            $this->closedTabs[] = $closed;

            return ['target_id' => $closed];
        }

        // A page scripted for this tab wins over one scripted for any tab, so two
        // tabs reading different pages can be told apart. Without it both would get
        // whatever answers() was told last, and a test driving two tabs would pass
        // while proving nothing — the same trap the per-URL scrape override exists
        // to avoid.
        if (isset($this->tabStepOutput[$tab][$action])) {
            return $this->tabStepOutput[$tab][$action];
        }

        if ($action !== 'scrape') {
            return $this->stepOutput[$action] ?? [];
        }

        $url = is_string($values['url'] ?? null) ? $values['url'] : null;

        if ($url !== null) {
            $this->scraped[] = $url;
        }

        // A page scripted for this URL wins; otherwise whatever scrapes() was last
        // told, which is what a test with one page and no URL is relying on.
        return ($url === null ? null : ($this->scrapes[$url] ?? null))
            ?? $this->stepOutput[$action]
            ?? [];
    }

    /**
     * Run a batch, recording the steps and answering each from the script.
     *
     * Reading steps answer from answers(); everything else succeeds with nothing. The
     * shape mirrors what RunBrowserBatchAction returns, including `failed_at`, so the
     * client's failure handling is exercised rather than bypassed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runSteps(string $token, array $payload): array
    {
        if ($this->isExpired($token)) {
            throw new SessionExpiredException('That browser session has closed.');
        }

        // Which tab this batch is for. A session sends none until Bridge has told it
        // one, and this fake never does, so a session's steps stay under one key.
        $tab = is_string($payload['target_id'] ?? null) && $payload['target_id'] !== ''
            ? $payload['target_id']
            : self::DEFAULT_TAB;

        $results = [];
        $index = 0;

        foreach ((array) ($payload['steps'] ?? []) as $step) {
            if (! is_array($step) || ! is_string($step['action'] ?? null)) {
                continue;
            }

            $action = $step['action'];
            $values = is_array($step['values'] ?? null) ? $step['values'] : [];

            $this->steps[$token][$tab][] = ['action' => $action, 'values' => $values];

            $failure = $this->failingSteps[$action] ?? null;

            if ($failure !== null && array_key_exists($action, $this->failingStepBudget)) {
                if ($this->failingStepBudget[$action] > 0) {
                    $this->failingStepBudget[$action]--;
                } else {
                    $failure = null;
                }
            }

            $results[] = [
                'index' => $index,
                'action' => $action,
                'success' => $failure === null,
                'exit_port' => $failure === null ? 'success' : 'failed',
                'output' => $failure === null ? $this->stepOutputFor($action, $values, $tab) : [],
                'error' => $failure,
            ];

            if ($failure !== null) {
                // Stops here, as the real batch does: the steps are a script, and
                // running the click after the navigate that never arrived does
                // something arbitrary to whatever page happens to be open.
                return [
                    'session' => $token,
                    'steps' => $results,
                    'output' => [],
                    'failed_at' => $index,
                    'target_id' => $tab === self::DEFAULT_TAB ? null : $tab,
                    'expires_at' => '2026-01-01T00:10:00+00:00',
                ];
            }

            $index++;
        }

        return [
            'session' => $token,
            'steps' => $results,
            'output' => [],
            'failed_at' => null,
            // Echoed back for a batch that named a tab, and deliberately withheld
            // for one that did not. Real Bridge answers with the tab it bound to
            // either way, which would have a session pin the tab it spawned with
            // and start naming it — true, but it would move a session's steps to a
            // second key here halfway through a test for no gain. The pinning
            // itself is covered against a real response in BrowserTabTest.
            'target_id' => $tab === self::DEFAULT_TAB ? null : $tab,
            'expires_at' => '2026-01-01T00:10:00+00:00',
        ];
    }

    private function isExpired(string $token): bool
    {
        return $this->expiredToken === '*' || in_array($token, $this->closed, true);
    }

    /**
     * A finished run. Faked runs never sit at `awaiting`, so wait() returns on its
     * first read and a test does not have to fake sleeping.
     *
     * @return array<string, mixed>
     */
    private function runResponse(string $hash): array
    {
        $provider = array_search($hash, $this->hashes, true);
        $scripted = is_string($provider) ? ($this->results[$provider] ?? null) : null;

        return [
            'hash' => $hash,
            'status' => $scripted['status'] ?? 'complete',
            'result' => $scripted['result'] ?? [],
            'error' => $scripted['error'] ?? null,
            'fatal' => $scripted['fatal'] ?? false,
            'can_retry' => false,
            'finished_at' => '2026-01-01T00:00:00.000000Z',
        ];
    }

    private function describeSteps(string $token): string
    {
        $steps = $this->stepsFor($token);

        if ($steps === []) {
            return 'No steps were driven on that session at all.';
        }

        return 'Drove: '.implode(', ', array_map(
            static fn (array $step): string => $step['action'],
            $steps,
        )).'.';
    }

    private function describeCalls(): string
    {
        if ($this->calls === []) {
            return 'Nothing was sent to Bridge at all.';
        }

        $described = array_map(
            static fn (array $call): string => "{$call['method']} {$call['path']}",
            $this->calls,
        );

        return 'Sent: '.implode(', ', $described).'.';
    }
}
