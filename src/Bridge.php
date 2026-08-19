<?php

declare(strict_types=1);

namespace SystemsX\Bridge;

use SystemsX\Bridge\Browser\BrowserSession;
use SystemsX\Bridge\Data\BookingRequest;
use SystemsX\Bridge\Data\Manifest;
use SystemsX\Bridge\Data\RunResult;
use SystemsX\Bridge\Enums\PlaybookType;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Exceptions\SessionExpiredException;
use SystemsX\Bridge\Http\Retry;
use SystemsX\Bridge\Http\Transport;
use SystemsX\Bridge\Playbooks\PendingRun;
use SystemsX\Bridge\Testing\BridgeFake;

/**
 * The entry point. Reach it with bridge(), or resolve it from the container.
 *
 * Two things live behind here: running a provider playbook Bridge already knows
 * how to run, and — once the browser half lands — driving a remote browser
 * directly for work that does not justify a playbook.
 */
final class Bridge
{
    private ?Manifest $manifest = null;

    /**
     * @param  int  $pollInterval  Seconds between polls while waiting on a run.
     * @param  int  $pollTimeout  Seconds to wait before giving up on one.
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly int $pollInterval = 2,
        private readonly int $pollTimeout = 300,
        private readonly int $stepsTimeout = 180,
    ) {}

    /**
     * Swap the transport for one that answers without a Bridge.
     *
     * The client itself stays real, so a consuming application's tests exercise the
     * payload this package would actually have sent rather than trusting a stub to
     * have built it the same way.
     *
     *     $bridge = Bridge::fake()->completes('jet2', ['reference' => '12345678']);
     *     $bridge->assertRanPlaybook('jet2', PlaybookType::Booking);
     */
    public static function fake(): BridgeFake
    {
        $fake = new BridgeFake;

        app()->instance(Transport::class, $fake);

        // The client is a scoped binding and may already hold the real transport
        // from an earlier resolve in this request; without this the fake would be
        // ignored by anything that had already called bridge().
        app()->forgetInstance(self::class);

        return $fake;
    }

    /**
     * What this Bridge can do.
     *
     * Fetched once per instance. It describes a deployment, not a request, and a
     * client that validates a booking against it should not pay for it every time.
     */
    public function manifest(bool $fresh = false): Manifest
    {
        if ($fresh || ! $this->manifest instanceof Manifest) {
            $this->manifest = Manifest::fromResponse(
                $this->transport->get('manifest', retry: Retry::Safe),
            );
        }

        return $this->manifest;
    }

    /**
     * Run a playbook Bridge already has for a provider.
     *
     * Returns as soon as the run is queued. Call wait() on the result to block:
     *
     *   $booking = bridge()->runPlaybook('jet2', PlaybookType::Booking, $request)->wait();
     *
     * A predefined playbook closes its browser when it finishes — RunProviderPlaybook
     * discards the lease in a finally — so there is nothing to clean up here.
     *
     * @param  BookingRequest|array<string, mixed>  $request  A search takes an array;
     *                                                        its payload is provider-
     *                                                        specific enough that a
     *                                                        DTO would only get in
     *                                                        the way.
     */
    public function runPlaybook(
        string $provider,
        PlaybookType $playbookType,
        BookingRequest|array $request,
        bool $validate = true,
    ): PendingRun {
        $payload = match ($playbookType) {
            PlaybookType::Booking => $this->bookingPayload($provider, $request, $validate),
            PlaybookType::Search => ['type' => $provider, ...(array) $request],
            PlaybookType::Schema => throw new BridgeException(
                'A schema playbook is run by Bridge on a schedule, not on request. Read the result with schema().',
            ),
        };

        $path = $playbookType === PlaybookType::Booking
            ? 'playbooks/booking'
            : 'playbooks/search';

        // Retry::Never: a replayed run request queues a second run and books twice.
        $response = $this->transport->post($path, $payload, Retry::Never);

        return new PendingRun(
            transport: $this->transport,
            hash: (string) ($response['hash'] ?? ''),
            status: (string) ($response['status'] ?? 'awaiting'),
            timeEstimate: isset($response['time_estimate']) && is_numeric($response['time_estimate'])
                ? (float) $response['time_estimate']
                : null,
            pollInterval: $this->pollInterval,
            pollTimeout: $this->pollTimeout,
        );
    }

    /**
     * Take a browser and drive it yourself.
     *
     * For work that does not justify a playbook. The browser is held open across
     * requests until close() — or until Bridge reaps it for being idle, so a caller
     * that may sit for a while should close and spawn again rather than assume.
     *
     *     $browser = bridge()->spawn();
     *
     *     $browser->navigate($url)
     *         ->type('input[name="q"]', 'hello')
     *         ->click('button[type="submit"]')
     *         ->wait(1500);
     *
     *     $content = $browser->getPageContent();
     *     $browser->close();
     *
     * Unlike a playbook, nothing closes this for you. A browser left open holds a
     * lease no playbook can borrow, until the reaper takes it.
     */
    public function spawn(): BrowserSession
    {
        // Retry::Never: a replayed spawn leases a second browser under a token the
        // first response already claimed, and nothing would ever close it.
        $response = $this->transport->post('browsers', retry: Retry::Never);

        $token = $response['session'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new BridgeException('Bridge opened a browser session but did not return a token for it.');
        }

        return new BrowserSession(
            transport: $this->transport,
            token: $token,
            expiresAt: is_string($response['expires_at'] ?? null) ? $response['expires_at'] : null,
            stepsTimeout: $this->stepsTimeout,
        );
    }

    /**
     * Pick a browser session up again from its token.
     *
     * Purely local — the token *is* the connection state, and nothing about the
     * underlying process is ever exposed. So this costs nothing, and a token stored
     * against a queued job works as well as one held in memory.
     *
     * Nothing is checked here. The first read will raise SessionExpiredException if
     * Bridge has since reaped it; call {@see BrowserSession::flush()} or check
     * {@see isOpen()} first if you would rather know before driving.
     */
    public function reconnect(string $token): BrowserSession
    {
        return new BrowserSession(
            transport: $this->transport,
            token: $token,
            stepsTimeout: $this->stepsTimeout,
        );
    }

    /**
     * Whether a session is still usable, without driving it.
     */
    public function isOpen(string $token): bool
    {
        try {
            return ($this->transport->get("browsers/{$token}", retry: Retry::Safe)['open'] ?? false) === true;
        } catch (SessionExpiredException) {
            return false;
        }
    }

    /**
     * Read a run by hash. For a caller that queued one earlier, or that was called
     * back on its return URL and wants the whole record.
     */
    public function run(string $hash): RunResult
    {
        return RunResult::fromResponse(
            $this->transport->get("runs/{$hash}", retry: Retry::Safe),
        );
    }

    /**
     * What a provider can be searched for.
     *
     * Needed before composing a search: Bridge validates `departure`, `destination`
     * and `duration` against exactly these lists.
     *
     * @return array<string, mixed>
     */
    public function schema(string $provider): array
    {
        $response = $this->transport->get("providers/{$provider}/schema", retry: Retry::Safe);

        /** @var array<string, mixed> $schema */
        $schema = is_array($response['schema'] ?? null) ? $response['schema'] : [];

        return $schema;
    }

    /**
     * @param  BookingRequest|array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function bookingPayload(string $provider, BookingRequest|array $request, bool $validate): array
    {
        $booking = $request instanceof BookingRequest
            ? $request
            : BookingRequest::from($request);

        if ($validate) {
            // Costs a manifest fetch on the first call and nothing after. What it
            // buys is a named field instead of a run that Bridge opens and then
            // hard-fails for a missing provider field.
            $booking->validateAgainst($this->manifest(), $provider);
        }

        return $booking->toPayload($provider);
    }
}
