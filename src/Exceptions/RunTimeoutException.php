<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * A playbook run did not finish inside the SDK's polling window.
 *
 * The run itself has not been cancelled — it is still going, or has already
 * failed on Bridge's side. The hash is carried so a caller can look it up later
 * rather than losing the run entirely.
 */
final class RunTimeoutException extends BridgeException
{
    public function __construct(string $message, public readonly string $hash)
    {
        parent::__construct($message);
    }
}
