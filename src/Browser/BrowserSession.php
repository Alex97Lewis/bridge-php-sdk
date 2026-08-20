<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser;

use Illuminate\Support\Sleep;
use SystemsX\Bridge\Browser\Concerns\DrivesRemoteBrowser;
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
 *
 * This drives the tab the browser spawned with. {@see onNewTab()} opens another on
 * the same browser, which drives its own page independently; the vocabulary for
 * driving either lives on {@see DrivesRemoteBrowser}.
 */
final class BrowserSession
{
    use DrivesRemoteBrowser;

    /** Tries at opening a tab before a busy browser is reported as one. */
    private const int OPEN_TAB_ATTEMPTS = 4;

    /** Multiplied by the attempt number, so the wait grows a little each time. */
    private const int OPEN_TAB_BACKOFF_MS = 120;

    /**
     * @param  int  $stepsTimeout  Seconds to allow a batch. Much longer than an ordinary
     *                             request: a single wait_for_element defaults to 30s
     *                             inside the driver, and a batch may hold several. Too
     *                             short and the client gives up while the server carries
     *                             on, leaving the browser mid-batch and the session
     *                             locked until its lock lapses.
     */
    public function __construct(
        Transport $transport,
        string $token,
        public readonly ?string $expiresAt = null,
        int $stepsTimeout = 180,
    ) {
        $this->transport = $transport;
        $this->token = $token;
        $this->stepsTimeout = $stepsTimeout;
        $this->queue = new StepQueue;
    }

    /*
    |--------------------------------------------------------------------------
    | Tabs
    |--------------------------------------------------------------------------
    */

    /**
     * Open a tab on this browser and drive it independently.
     *
     * Anything chained on what comes back runs on that tab, and this session carries
     * on wherever it already was:
     *
     *     $browser = bridge()->spawn();
     *
     *     $index = $browser->scrape('https://example.com/');
     *
     *     $tab = $browser->onNewTab();
     *     $page = $tab->scrape($index->urls()[0]);
     *     $tab->close();
     *
     * Unlike the chainable methods this sends immediately rather than queueing, and
     * deliberately: the tab's id has to exist before anything can be addressed to it.
     * That is what keeps this tab off the session's page, and what lets two tabs be
     * driven at once — Bridge locks a batch against the tab it names, so batches on
     * different tabs no longer wait for each other.
     *
     * Tabs are capped per browser (`max_tabs_per_session` in the manifest). Close one
     * when you are done with it; a tab left open holds a live page in the browser
     * process until the browser itself goes.
     *
     * @throws BridgeException When Bridge opened no tab, or would not.
     */
    public function onNewTab(): BrowserTab
    {
        // Flushed first, so a queue left pending on this session runs on this
        // session's tab. Without it those steps would go in the same request and
        // land after the open, and Bridge leaves the driver bound to the tab it
        // has just made — so they would run on the new tab instead.
        $this->flush();

        $output = $this->openTabOutput();

        $targetId = $output['target_id'] ?? null;

        if (! is_string($targetId) || $targetId === '') {
            throw new BridgeException('Bridge opened a tab but did not return an id for it.');
        }

        return new BrowserTab(
            transport: $this->transport,
            token: $this->token,
            targetId: $targetId,
            stepsTimeout: $this->stepsTimeout,
        );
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
     * Give the browser up, and every tab on it with it.
     *
     * Flushes first, so a queue left pending is not silently discarded — a caller
     * ending with `->click(…)->close()` means for the click to happen.
     *
     * To be rid of one tab and keep the browser, close the tab instead:
     * {@see BrowserTab::close()}.
     */
    public function close(): void
    {
        $this->flush();

        $this->transport->delete("browsers/{$this->token}");
    }

    /**
     * Ask for a tab, waiting out a browser that is momentarily busy.
     *
     * Opening names no tab, so Bridge locks it against the session's own — and that
     * lock refuses rather than queues. Several processes asking for a tab at the same
     * moment would therefore have one succeed and the rest told the browser was busy,
     * which is exactly what a caller fanning out to work in parallel does first.
     *
     * Opening a tab takes a fraction of a second, so waiting briefly and asking again
     * is the right answer where failing is not. Only a busy refusal is retried;
     * anything else — the tab limit, a driver that cannot hold a tab — is a real
     * answer and is passed straight on.
     *
     * Better still is to open the tabs before fanning out, in one process, and hand a
     * tab to each worker: nothing contends and nothing waits. See the README.
     *
     * @return array<string, mixed>
     */
    private function openTabOutput(): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->read('open_tab');
            } catch (StepFailedException $failure) {
                $busy = str_contains((string) $failure->reason, 'busy with another batch');

                if (! $busy || $attempt >= self::OPEN_TAB_ATTEMPTS) {
                    throw $failure;
                }

                Sleep::for(self::OPEN_TAB_BACKOFF_MS * $attempt)->milliseconds();
            }
        }
    }
}
