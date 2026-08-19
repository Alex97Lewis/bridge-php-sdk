<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Browser;

/**
 * Steps waiting to be sent.
 *
 * Deliberately dumb — it holds an ordered list and hands it over. What makes the
 * queue worth having is on BrowserSession, which decides when it drains.
 */
final class StepQueue
{
    /** @var list<PendingStep> */
    private array $steps = [];

    public function push(PendingStep $step): void
    {
        $this->steps[] = $step;
    }

    public function isEmpty(): bool
    {
        return $this->steps === [];
    }

    public function count(): int
    {
        return count($this->steps);
    }

    /**
     * @return list<PendingStep>
     */
    public function all(): array
    {
        return $this->steps;
    }

    /**
     * @return list<array{action: string, values: array<string, mixed>}>
     */
    public function toPayload(): array
    {
        return array_map(static fn (PendingStep $step): array => $step->toPayload(), $this->steps);
    }

    public function at(int $index): ?PendingStep
    {
        return $this->steps[$index] ?? null;
    }

    /**
     * Empty the queue and return what was in it, so a flush cannot send the same
     * step twice if it is called again while a request is in flight.
     *
     * @return list<PendingStep>
     */
    public function drain(): array
    {
        $steps = $this->steps;
        $this->steps = [];

        return $steps;
    }
}
