<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * A step in a batch failed.
 *
 * Carries where the step was queued as well as what went wrong, because batching's
 * one real cost is that a failure surfaces at flush time rather than at the call that
 * caused it. Without the origin, a caller gets "step 3 failed" and has to count method
 * calls backwards to find the line.
 */
final class StepFailedException extends BridgeException
{
    /**
     * @param  int  $index  Position in the batch, zero-based.
     * @param  list<array<string, mixed>>  $steps  Every step's result, including the ones that succeeded.
     */
    public function __construct(
        string $message,
        public readonly string $action,
        public readonly int $index,
        public readonly ?string $reason = null,
        public readonly array $steps = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public static function forStep(
        string $action,
        int $index,
        ?string $reason,
        string $origin,
        array $steps = [],
    ): self {
        return new self(
            sprintf(
                'Bridge step %d [%s] failed%s: %s',
                $index + 1,
                $action,
                $origin,
                $reason ?? 'no reason given',
            ),
            $action,
            $index,
            $reason,
            $steps,
        );
    }
}
