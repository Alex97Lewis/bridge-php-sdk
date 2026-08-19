<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Http;

/**
 * Whether a request may be replayed after a timeout or a 5xx.
 *
 * Not a detail the transport can decide for itself. A batch of browser steps
 * that timed out after its click landed has already changed the page, so
 * replaying it clicks twice; queueing a playbook run twice books twice. Reads
 * are free to retry. Every call site states which it is.
 */
enum Retry
{
    /** Replaying this has no effect beyond the first success. */
    case Safe;

    /** Replaying this may duplicate work that already happened. */
    case Never;
}
