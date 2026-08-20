<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser\Concerns;

use SystemsX\Bridge\Browser\PendingStep;
use SystemsX\Bridge\Browser\StepQueue;
use SystemsX\Bridge\Data\ScrapeResult;
use SystemsX\Bridge\Exceptions\StepFailedException;
use SystemsX\Bridge\Http\Retry;
use SystemsX\Bridge\Http\Transport;

/**
 * Everything a caller can do to a page, shared by a session and by one of its tabs.
 *
 * The two differ in almost nothing: a session is the tab a browser spawned with, a
 * tab is one it was asked for later, and both drive a page by posting steps against
 * the same session token. What differs is only which tab the steps name — see
 * {@see tabContext()} — and what close() means, which is why that stays on each
 * class rather than living here.
 *
 * Named for App\Browser\Support\DrivesBrowser on the Bridge side, which plays the
 * same part for a playbook: one vocabulary, several things that speak it.
 */
trait DrivesRemoteBrowser
{
    /** The session's token. A tab is addressed through its session, not beside it. */
    public readonly string $token;

    private readonly Transport $transport;

    private readonly int $stepsTimeout;

    private readonly StepQueue $queue;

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
     * Every step's output from the last send, in order.
     *
     * A read answers from the last step because that is its own; scrapeAll() is the
     * one caller that sends many reads at once and needs all of them.
     *
     * @var list<array<string, mixed>>
     */
    private array $stepOutputs = [];

    /**
     * The tab this handle drives, once known.
     *
     * Null until the first batch comes back, because a session is not told which
     * tab it spawned with. From then on every batch names it, which is what stops
     * two handles fighting over one page: `browsers.active_target_id` on the Bridge
     * side is a single pointer that any batch may move, so a handle that sent no
     * tab would follow whatever moved it last.
     */
    private ?string $boundTargetId = null;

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
     * One step, and it belongs before the navigation that should carry the session.
     * It used to be two, either side of the navigate, because localStorage cannot be
     * written until a page from the session's own origin is open — but that is a
     * property of one browser driver, and the server's drivers now each hold their
     * own restore back until they can complete it. A caller no longer pays for it.
     */
    public function restoreSession(string $key): self
    {
        return $this->queue(PendingStep::from('restore_session', ['session_key' => $key]));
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
     * Read a page as a document, on the browser this session already holds.
     *
     * Pass a URL to go there first; pass nothing to read the page the session is
     * already on. Both keep the same browser, so a caller can walk from one page
     * to the next on one lease — following a link out of one scrape into the next:
     *
     *     $browser = bridge()->spawn();
     *
     *     $page = $browser->scrape('https://example.com/');
     *     $next = $browser->scrape($page->urls()[0]);
     *
     *     $browser->close();
     *
     * A read, so it flushes: everything queued before it — the sign-in, the
     * navigation — runs first, in the same request, and the scrape sees the page
     * they produced. That is what makes this the way to scrape behind a login,
     * where bridge()->scrape() cannot be: that one brings its own browser for
     * every call and would arrive at the sign-in form.
     *
     *     $page = $browser->restoreSession($key)->scrape($url);
     *
     * @param  string|null  $url  Load this first. Null reads the current page.
     * @param  int|null  $maxLength  Characters of HTML to read before truncating.
     * @param  bool  $includeHtml  False to leave the raw HTML out of the response.
     *                             It is larger than everything else here put
     *                             together, and a caller reading the markdown and
     *                             the links should not have to receive it.
     */
    public function scrape(?string $url = null, ?int $maxLength = null, bool $includeHtml = true): ScrapeResult
    {
        return ScrapeResult::fromResponse(
            $this->read('scrape', $this->scrapeValues($url, $maxLength, $includeHtml)),
        );
    }

    /**
     * Read many pages in as few requests as possible.
     *
     * The fast way to sweep a list of URLs, and the difference is not small. A
     * request per page spends most of its time on the request rather than the page:
     * every batch authenticates, takes a lock, opens a websocket to Chrome and
     * closes it again, which measured at about 0.45s against 0.15s of actual page
     * load. Sent as one batch of steps that overhead is paid once for the whole
     * slice instead of once per page — roughly three times faster on twenty-odd
     * pages, and more the longer the list.
     *
     *     $pages = $browser->scrapeAll($index->urls());
     *
     *     foreach ($pages as $url => $page) {
     *         $page->title;
     *         $page->markdown;
     *     }
     *
     * Faster still across several tabs, since batches on different tabs no longer
     * wait for each other — a tab each, and a slice each:
     *
     *     $tabs = collect(range(1, 4))->map(fn () => $browser->onNewTab());
     *
     *     $pages = Concurrency::run($tabs->zip(collect($urls)->split(4))
     *         ->map(fn ($pair) => fn () => $pair[0]->scrapeAll($pair[1]->all()))
     *         ->all());
     *
     * Keyed by the URL asked for. A page that could not be read is simply absent
     * rather than throwing, because one dead link in fifty should not cost the other
     * forty-nine — the same reasoning UrlProbe uses on the Bridge side. Compare
     * array_keys() against what you asked for to see what did not answer.
     *
     * `includeHtml` defaults to *false* here where scrape() defaults to true. The
     * HTML is by far the largest field, and fifty pages of it is megabytes of JSON
     * for something a bulk caller rarely wants.
     *
     * @param  list<string>  $urls
     * @param  int  $perBatch  URLs per request. Bridge caps a batch at
     *                         `max_batch_steps` steps — fifty by default — and the
     *                         whole slice shares one request timeout, so a long list
     *                         is sent as several batches.
     * @return array<string, ScrapeResult>
     */
    public function scrapeAll(array $urls, bool $includeHtml = false, int $perBatch = 25): array
    {
        // Anything already queued belongs to the page this handle is on, not to the
        // sweep, so it goes first and on its own.
        $this->flush();

        $wanted = array_values(array_unique(array_filter(
            $urls,
            static fn (string $url): bool => $url !== '',
        )));

        $results = [];

        foreach (array_chunk($wanted, max(1, $perBatch)) as $slice) {
            foreach ($this->scrapeSlice($slice, $includeHtml) as $url => $page) {
                $results[$url] = $page;
            }
        }

        return $results;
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

    /**
     * Send anything queued, without needing a value back.
     *
     * @return array<string, mixed> The run's accumulated output.
     */
    public function flush(): array
    {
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
     * The run's accumulated output from the last flush, for values a step stored under
     * a key with `store_as`.
     *
     * @return array<string, mixed>
     */
    public function output(): array
    {
        return $this->output;
    }

    /**
     * One batch of scrapes, resuming past any URL that would not load.
     *
     * Bridge stops a batch at its first failed step, which is right for a script and
     * wrong for a sweep — so a failure is not the end here. The exception carries
     * every step's result and the index that failed, which is enough to keep what did
     * load, drop the one that did not, and send the rest.
     *
     * @param  list<string>  $urls
     * @return array<string, ScrapeResult>
     */
    private function scrapeSlice(array $urls, bool $includeHtml): array
    {
        $results = [];
        $pending = $urls;

        while ($pending !== []) {
            foreach ($pending as $url) {
                $this->queue->push(PendingStep::from('scrape', $this->scrapeValues($url, null, $includeHtml)));
            }

            $steps = $this->queue->drain();

            try {
                $this->send($steps);
                $outputs = $this->stepOutputs;
                $spent = count($pending);
            } catch (StepFailedException $failure) {
                $outputs = array_map(
                    static fn (array $step): array => is_array($step['output'] ?? null) ? $step['output'] : [],
                    $failure->steps,
                );

                // Everything up to and including the failure has been attempted.
                $spent = $failure->index + 1;
            }

            foreach (array_slice($pending, 0, $spent) as $index => $url) {
                $output = $outputs[$index] ?? [];

                // The failed step's output is empty, which is how it is skipped.
                if ($output !== []) {
                    $results[$url] = ScrapeResult::fromResponse($output);
                }
            }

            $pending = array_slice($pending, $spent);
        }

        return $results;
    }

    /**
     * The values a scrape step carries, shared by scrape() and scrapeAll().
     *
     * @return array<string, mixed>
     */
    private function scrapeValues(?string $url, ?int $maxLength, bool $includeHtml): array
    {
        $values = [];

        if ($url !== null) {
            $values['url'] = $url;
        }

        if ($maxLength !== null) {
            $values['max_length'] = $maxLength;
        }

        if (! $includeHtml) {
            $values['include_html'] = false;
        }

        return $values;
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
        $payload = array_map(static fn (PendingStep $step): array => $step->toPayload(), $steps);

        // Retry::Never — a batch that timed out after its click landed has already
        // changed the page, so replaying it clicks twice.
        $response = $this->transport->post(
            "browsers/{$this->token}/steps",
            ['steps' => $payload, ...$this->tabContext()],
            Retry::Never,
            $this->stepsTimeout,
        );

        /** @var list<array<string, mixed>> $results */
        $results = is_array($response['steps'] ?? null) ? $response['steps'] : [];

        /** @var array<string, mixed> $output */
        $output = is_array($response['output'] ?? null) ? $response['output'] : [];

        $this->output = [...$this->output, ...$output];
        $this->lastOutput = [];
        $this->stepOutputs = array_map(
            static fn (array $step): array => is_array($step['output'] ?? null) ? $step['output'] : [],
            $results,
        );

        // Pin the tab before checking for failure: a batch that ran and then had
        // a step fail was still on a tab, and the next call should go back to it
        // rather than wherever the browser's shared pointer has drifted to.
        if ($this->boundTargetId === null && is_string($response['target_id'] ?? null)) {
            $this->boundTargetId = $response['target_id'];
        }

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
     * The tab to run against, as sent alongside the steps.
     *
     * Empty until the tab is known, which is the correct thing to send then too:
     * Bridge binds to the browser's last known tab when nobody names one, and for
     * a session's very first batch that is the tab it spawned with.
     *
     * @return array<string, mixed>
     */
    private function tabContext(): array
    {
        return $this->boundTargetId === null ? [] : ['target_id' => $this->boundTargetId];
    }
}
