<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser;

use Illuminate\Support\Facades\Log;
use SystemsX\Bridge\Data\ScrapeResult;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Exceptions\StepFailedException;
use SystemsX\Bridge\Http\Retry;
use SystemsX\Bridge\Http\Transport;

/**
 * A browser held open on Bridge, driven from here.
 *
 * Mutating calls queue and return $this; a read sends everything queued in one
 * request and answers from its own step. So this:
 *
 *     $browser->navigate($url)
 *         ->type('input[name="username"]', 'username')
 *         ->click('button[name="submit"]')
 *         ->wait(1500);
 *
 *     if ($browser->canSeeText('Username / Password incorrect')) { … }
 *
 * costs one round trip, not five. That is not only about latency: every step on
 * Bridge's side otherwise pays its own cache lock, socket connect and websocket
 * handshake, and — the part that actually forces this design — Bridge builds a fresh
 * ExecutionContext per request, so collected data cannot carry between steps that
 * arrive separately.
 *
 * The cost is that a failure surfaces when the queue drains rather than at the call
 * that caused it. {@see PendingStep} captures each call's own file and line so the
 * exception can name it anyway.
 */
final class BrowserSession
{
    private readonly StepQueue $queue;

    /**
     * Set by restoreSession() and cleared by the next navigate().
     *
     * Restoring is two steps either side of a navigation: cookies must go in before
     * the request that carries them, and localStorage can only be written once a page
     * from the session's own origin is open — there is no origin on about:blank. A
     * caller writing `restoreSession($key)->navigate($url)` has no way to know that, so
     * it is done here.
     */
    private ?string $pendingStorageKey = null;

    /**
     * The context accumulated by the last flush, so collect() and friends can read
     * values a step stored under a key.
     *
     * @var array<string, mixed>
     */
    private array $output = [];

    /** Whether to send each step as it is queued, for debugging. */
    private bool $eager = false;

    /**
     * @var array<string, mixed> The output of the final step of the last send.
     */
    private array $lastOutput = [];

    /**
     * @param  int  $stepsTimeout  Seconds to allow a batch. Much longer than an ordinary
     *                             request: a single wait_for_element defaults to 30s
     *                             inside the driver, and a batch may hold several. Too
     *                             short and the client gives up while the server carries
     *                             on, leaving the browser mid-batch and the session
     *                             locked until its lock lapses.
     */
    public function __construct(
        private readonly Transport $transport,
        public readonly string $token,
        public readonly ?string $expiresAt = null,
        private readonly int $stepsTimeout = 180,
    ) {
        $this->queue = new StepQueue;
    }

    /*
    |--------------------------------------------------------------------------
    | Chainable
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, string>  $headers
     */
    public function navigate(string $url, array $headers = []): self
    {
        $this->queue(PendingStep::from('navigate', array_filter([
            'url' => $url,
            'headers' => $headers === [] ? null : json_encode($headers),
        ], static fn (mixed $value): bool => $value !== null)));

        // The second half of a restore, now that there is an origin to write into.
        if ($this->pendingStorageKey !== null) {
            $this->queue(PendingStep::from('restore_session', [
                'session_key' => $this->pendingStorageKey,
                'cookies' => false,
                'storage' => true,
            ]));

            $this->pendingStorageKey = null;
        }

        return $this;
    }

    public function type(string $selector, string $value): self
    {
        return $this->queue(PendingStep::from('input', ['selector' => $selector, 'value' => $value]));
    }

    public function click(string $selector): self
    {
        return $this->queue(PendingStep::from('click', ['selector' => $selector]));
    }

    /**
     * Wait a fixed number of milliseconds.
     *
     * Prefer waitFor() where there is something to wait for: a sleep long enough to be
     * reliable is almost always longer than the page needs.
     */
    public function wait(int $milliseconds): self
    {
        return $this->queue(PendingStep::from('sleep', ['duration' => $milliseconds]));
    }

    public function waitFor(string $selector, ?int $timeoutMilliseconds = null): self
    {
        return $this->queue(PendingStep::from('wait_for_element', array_filter([
            'selector' => $selector,
            'timeout' => $timeoutMilliseconds,
        ], static fn (mixed $value): bool => $value !== null)));
    }

    /**
     * Wait until a JavaScript expression is true.
     */
    public function waitUntil(string $expression, ?int $timeoutMilliseconds = null): self
    {
        return $this->queue(PendingStep::from('wait_for_condition', array_filter([
            'script' => $expression,
            'timeout' => $timeoutMilliseconds,
        ], static fn (mixed $value): bool => $value !== null)));
    }

    /**
     * Restore a session stored earlier with storeSession().
     *
     * Expands into two steps, either side of the next navigate() — see
     * $pendingStorageKey. Calling this without a following navigate() restores the
     * cookies only, which is why flush() complains about it.
     */
    public function restoreSession(string $key): self
    {
        $this->queue(PendingStep::from('restore_session', [
            'session_key' => $key,
            'cookies' => true,
            'storage' => false,
        ]));

        $this->pendingStorageKey = $key;

        return $this;
    }

    /*
    |--------------------------------------------------------------------------
    | Reads — each one flushes
    |--------------------------------------------------------------------------
    */

    public function canSeeText(string $text, bool $caseSensitive = false): bool
    {
        $output = $this->read('can_see_text', ['text' => $text, 'case_sensitive' => $caseSensitive]);

        return (bool) ($output['seen'] ?? false);
    }

    public function getPageUrl(): string
    {
        return (string) ($this->read('get_page_url')['url'] ?? '');
    }

    public function getPageContent(?int $maxLength = null): string
    {
        $values = $maxLength === null ? [] : ['max_length' => $maxLength];

        return (string) ($this->read('get_page_content', $values)['content'] ?? '');
    }

    public function getText(string $selector): string
    {
        return (string) ($this->read('get_text', ['selector' => $selector])['text'] ?? '');
    }

    /**
     * Run a script and answer with its return value.
     */
    public function script(string $expression): mixed
    {
        return $this->read('execute_script', ['script' => $expression])['result'] ?? null;
    }

    /**
     * Collect structured data from the page.
     *
     * @param  array<string, mixed>  $values  A collect specification, as the Playground builds one.
     * @return array<string, mixed>
     */
    public function collect(array $values = []): array
    {
        $output = $this->read('collect', $values);

        /** @var array<string, mixed> $collected */
        $collected = is_array($output['collected'] ?? null) ? $output['collected'] : $output;

        return $collected;
    }

    /**
     * Read this page as a document.
     *
     * A read, so it flushes: everything queued before it — the sign-in, the
     * navigation — runs first, in the same request, and the scrape sees the page
     * they produced. That is what makes this the way to scrape behind a login,
     * where bridge()->scrape() cannot be: that one brings its own browser and
     * would arrive at the sign-in form.
     *
     *     $page = $browser->restoreSession($key)->navigate($url)->scrape();
     *     $page->markdown;
     *
     * @param  int|null  $maxLength  Characters of HTML to read before truncating.
     * @param  bool  $includeHtml  False to leave the raw HTML out of the response.
     *                             It is larger than everything else here put
     *                             together, and a caller reading the markdown and
     *                             the links should not have to receive it.
     */
    public function scrape(?int $maxLength = null, bool $includeHtml = true): ScrapeResult
    {
        $values = [];

        if ($maxLength !== null) {
            $values['max_length'] = $maxLength;
        }

        if (! $includeHtml) {
            $values['include_html'] = false;
        }

        return ScrapeResult::fromResponse($this->read('scrape', $values));
    }

    /**
     * A screenshot, base64 encoded.
     */
    public function screenshot(): ?string
    {
        $output = $this->read('screenshot');
        $shot = $output['screenshot'] ?? $output['image'] ?? null;

        return is_string($shot) ? $shot : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Sessions and lifecycle
    |--------------------------------------------------------------------------
    */

    /**
     * Store this browser's signed-in state and get a key for it.
     *
     * Flushes first: a session captured before the login steps have run is not a
     * session. Only the key crosses the wire — the cookies stay on Bridge.
     */
    public function storeSession(): string
    {
        $this->flush();

        // The steps timeout, not the default: capturing a session attaches to the
        // browser and reads its cookies and localStorage, which is a round trip to
        // Chrome rather than a database read.
        $response = $this->transport->post(
            "browsers/{$this->token}/sessions",
            retry: Retry::Never,
            timeout: $this->stepsTimeout,
        );

        $key = $response['key'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new BridgeException('Bridge stored the session but did not return a key for it.');
        }

        return $key;
    }

    /**
     * Send anything queued, without needing a value back.
     *
     * @return array<string, mixed> The run's accumulated output.
     */
    public function flush(): array
    {
        if ($this->pendingStorageKey !== null) {
            // Cookies were restored and localStorage never was, because nothing was
            // navigated afterwards. Logged rather than thrown: a cookies-only restore
            // is legitimate for a site that keeps nothing in localStorage, so this is
            // not an error — but a caller one navigate() away from a working session
            // would otherwise spend a while wondering why it is signed out.
            Log::warning(
                'Bridge: restoreSession() was flushed without a following navigate(), so only cookies were restored. '
                .'localStorage can only be written once a page from the session\'s own origin is open.',
                ['session' => $this->token],
            );

            $this->pendingStorageKey = null;
        }

        if ($this->queue->isEmpty()) {
            return $this->output;
        }

        return $this->send($this->queue->drain());
    }

    /**
     * Send each step as it is queued from now on.
     *
     * For debugging a provider that misbehaves halfway through a batch: errors then
     * surface at the call that caused them. Slower, and collected data no longer
     * carries between steps, because Bridge builds a context per request.
     */
    public function eager(bool $eager = true): self
    {
        $this->eager = $eager;

        return $this;
    }

    /**
     * Give the browser up.
     *
     * Flushes first, so a queue left pending is not silently discarded — a caller
     * ending with `->click(…)->close()` means for the click to happen.
     */
    public function close(): void
    {
        $this->flush();

        $this->transport->delete("browsers/{$this->token}");
    }

    /**
     * The run's accumulated output from the last flush, for values a step stored under
     * a key with `store_as`.
     *
     * @return array<string, mixed>
     */
    public function output(): array
    {
        return $this->output;
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    private function queue(PendingStep $step): self
    {
        $this->queue->push($step);

        if ($this->eager) {
            $this->send($this->queue->drain());
        }

        return $this;
    }

    /**
     * Queue a reading step, flush, and answer with that step's output.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function read(string $action, array $values = []): array
    {
        $step = PendingStep::from($action, $values);
        $this->queue->push($step);

        $steps = $this->queue->drain();
        $this->send($steps);

        return $this->lastOutput;
    }

    /**
     * @param  list<PendingStep>  $steps
     * @return array<string, mixed>
     */
    private function send(array $steps): array
    {
        if ($this->pendingStorageKey !== null && ! $this->hasNavigate($steps)) {
            // Left set on purpose: a later navigate() in the same session can still
            // complete the restore, so this is only a warning once the caller stops.
        }

        $payload = array_map(static fn (PendingStep $step): array => $step->toPayload(), $steps);

        // Retry::Never — a batch that timed out after its click landed has already
        // changed the page, so replaying it clicks twice.
        $response = $this->transport->post(
            "browsers/{$this->token}/steps",
            ['steps' => $payload],
            Retry::Never,
            $this->stepsTimeout,
        );

        /** @var list<array<string, mixed>> $results */
        $results = is_array($response['steps'] ?? null) ? $response['steps'] : [];

        /** @var array<string, mixed> $output */
        $output = is_array($response['output'] ?? null) ? $response['output'] : [];

        $this->output = [...$this->output, ...$output];
        $this->lastOutput = [];

        $failedAt = $response['failed_at'] ?? null;

        if (is_int($failedAt)) {
            $failed = $results[$failedAt] ?? [];
            $step = $steps[$failedAt] ?? null;

            throw StepFailedException::forStep(
                action: is_string($failed['action'] ?? null) ? $failed['action'] : ($step->action ?? 'unknown'),
                index: $failedAt,
                reason: is_string($failed['error'] ?? null) ? $failed['error'] : null,
                origin: $step?->origin() ?? '',
                steps: $results,
            );
        }

        $last = $results === [] ? [] : $results[count($results) - 1];
        $this->lastOutput = is_array($last['output'] ?? null) ? $last['output'] : [];

        return $this->output;
    }

    /**
     * @param  list<PendingStep>  $steps
     */
    private function hasNavigate(array $steps): bool
    {
        foreach ($steps as $step) {
            if ($step->action === 'navigate') {
                return true;
            }
        }

        return false;
    }
}
