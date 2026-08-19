<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Playbooks;

use Illuminate\Support\Sleep;
use SystemsX\Bridge\Data\RunResult;
use SystemsX\Bridge\Exceptions\RunTimeoutException;
use SystemsX\Bridge\Http\Retry;
use SystemsX\Bridge\Http\Transport;

/**
 * A queued playbook run, and the handle to wait on it.
 *
 * Bridge answers a run request with a hash rather than a result, because a booking
 * takes tens of seconds of driving a real browser. A caller that wants to block
 * calls {@see wait()}, which polls from here.
 *
 * Polling client-side rather than using Bridge's `wait_live`, which holds a Bridge
 * request open for up to five minutes. Bridge runs on Octane with a bounded worker
 * count, so a handful of waiting callers can occupy workers doing nothing but
 * sleeping. This way the waiting costs the caller, which is where it belongs.
 */
final readonly class PendingRun
{
    /**
     * @param  float|null  $timeEstimate  Seconds this provider usually takes, from
     *                                    its own history. Null when there is none
     *                                    to average.
     */
    public function __construct(
        private Transport $transport,
        public string $hash,
        public string $status,
        public ?float $timeEstimate = null,
        private int $pollInterval = 2,
        private int $pollTimeout = 300,
    ) {}

    /**
     * Read the run once, without waiting.
     */
    public function fresh(): RunResult
    {
        return RunResult::fromResponse(
            $this->transport->get("runs/{$this->hash}", retry: Retry::Safe),
        );
    }

    /**
     * Block until the run finishes.
     *
     * The first read happens before the first sleep: a run refused before it was
     * ever dispatched — a reference already attempted with the same wrong
     * credentials — is already finished, and sleeping first would charge the
     * caller for an answer that was written before it asked.
     *
     * @param  int|null  $timeout  Seconds to wait for. Defaults to the configured
     *                             poll timeout, which should stay at or above
     *                             Bridge's own 300s run timeout.
     *
     * @throws RunTimeoutException
     */
    public function wait(?int $timeout = null): RunResult
    {
        $deadline = time() + ($timeout ?? $this->pollTimeout);

        do {
            $result = $this->fresh();

            if ($result->isFinished()) {
                return $result;
            }

            Sleep::for($this->pollInterval)->seconds();
        } while (time() < $deadline);

        throw new RunTimeoutException(
            sprintf(
                'Run [%s] had not finished after %ds. It has not been cancelled — read it later with run(%s).',
                $this->hash,
                $timeout ?? $this->pollTimeout,
                $this->hash,
            ),
            $this->hash,
        );
    }
}
