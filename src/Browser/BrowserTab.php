<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser;

use SystemsX\Bridge\Browser\Concerns\DrivesRemoteBrowser;
use SystemsX\Bridge\Http\Transport;

/**
 * One tab of a held browser, driven on its own.
 *
 * Opened with {@see BrowserSession::onNewTab()} and driven with the same vocabulary
 * as the session it came from — every step it sends names this tab, so it reads and
 * clicks its own page and leaves the session's alone:
 *
 *     $tab = $browser->onNewTab();
 *
 *     $page = $tab->navigate($url)->scrape();
 *
 *     $tab->close();
 *
 * Batches the way a session does, so a chain plus a read is still one request.
 *
 * Kept in this namespace rather than a directory of its own on purpose:
 * {@see PendingStep::from()} decides whether a stack frame belongs to this package
 * by looking for `/src/Browser/` in its path, and a tab class outside that would
 * make every StepFailedException blame the SDK rather than the caller's own line.
 */
final class BrowserTab
{
    use DrivesRemoteBrowser;

    private bool $closed = false;

    /**
     * @param  string  $token  The session's token. A tab has no token of its own — it
     *                         is addressed as a tab *of* its session, and closing the
     *                         session closes it.
     * @param  string  $targetId  The tab, as Bridge named it.
     */
    public function __construct(
        Transport $transport,
        string $token,
        public readonly string $targetId,
        int $stepsTimeout = 180,
    ) {
        $this->transport = $transport;
        $this->token = $token;
        $this->stepsTimeout = $stepsTimeout;
        $this->queue = new StepQueue;

        // Known from the start, unlike a session's: onNewTab() was told it by the
        // step that opened this tab, so every batch from here names it and none of
        // them can be dragged onto another tab's page.
        $this->boundTargetId = $targetId;
    }

    /**
     * Whether this tab has been closed from here.
     *
     * Only what this handle did — it cannot see the browser being closed out from
     * under it, which is the ordinary way a tab ends.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Close this tab. The browser and its other tabs carry on.
     *
     * Flushes first, for the same reason the session's close does: a queue left
     * pending is work the caller asked for.
     *
     * Idempotent, so a caller closing in a `finally` after an earlier close is not
     * told it has a bug. Use {@see BrowserSession::close()} to give up the browser
     * itself; there is no need to close every tab first.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->flush();

        // Named rather than left to default to "the current tab": the batch binds
        // to this tab anyway, but saying which one means a close cannot land on a
        // different page if that ever stops being true.
        $this->read('close_tab', ['target_id' => $this->targetId]);

        $this->closed = true;
    }
}
