<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser;

/**
 * One queued step, and where it was asked for.
 *
 * The origin frame is the whole point. Batching means a failure surfaces when the
 * queue flushes rather than at the call that caused it, so without this a caller
 * gets "step 3 failed" and has to count method calls to find out which line that
 * was. With it, the exception names the file and line.
 */
final readonly class PendingStep
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public string $action,
        public array $values = [],
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    /**
     * Capture the caller's own frame.
     *
     * Walks out of the SDK rather than taking a fixed depth: the fluent methods call
     * each other — `type()` and `click()` both go through `queue()` — so a fixed
     * offset names the wrong line for half of them.
     *
     * @param  array<string, mixed>  $values
     */
    public static function from(string $action, array $values = []): self
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);

        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;

            if (is_string($file) && ! str_contains($file, DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Browser')) {
                return new self($action, $values, $file, $frame['line'] ?? null);
            }
        }

        return new self($action, $values);
    }

    /**
     * @return array{action: string, values: array<string, mixed>}
     */
    public function toPayload(): array
    {
        return ['action' => $this->action, 'values' => $this->values];
    }

    /**
     * "at /app/Foo.php:31", or nothing when the frame could not be found.
     */
    public function origin(): string
    {
        if ($this->file === null) {
            return '';
        }

        return " at {$this->file}:{$this->line}";
    }
}
