<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Data;

/**
 * A playbook run, as GET /external/v1/runs/{hash} reports it.
 *
 * `result` is left as an array on purpose. Its shape is Bridge's BookingData or
 * SearchData, which differ per playbook type and change as providers are worked
 * on; mirroring those twenty-odd classes here would be a second definition to keep
 * in step, and the package's fixture tests pin the shape without needing one.
 */
final readonly class RunResult
{
    public const string STATUS_AWAITING = 'awaiting';

    public const string STATUS_RUNNING = 'running';

    public const string STATUS_COMPLETE = 'complete';

    public const string STATUS_FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $raw  The whole response, for anything not surfaced here.
     */
    public function __construct(
        public string $hash,
        public string $status,
        public array $result = [],
        public ?string $error = null,
        public bool $fatal = false,
        public bool $canRetry = false,
        public ?string $finishedAt = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        /** @var array<string, mixed> $result */
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];

        return new self(
            hash: (string) ($payload['hash'] ?? ''),
            status: (string) ($payload['status'] ?? ''),
            result: $result,
            error: is_string($payload['error'] ?? null) ? $payload['error'] : null,
            fatal: (bool) ($payload['fatal'] ?? false),
            canRetry: (bool) ($payload['can_retry'] ?? false),
            finishedAt: is_string($payload['finished_at'] ?? null) ? $payload['finished_at'] : null,
            raw: $payload,
        );
    }

    /**
     * Whether the run has stopped, either way. What a poll loop asks.
     */
    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETE, self::STATUS_FAILED], true);
    }

    public function isComplete(): bool
    {
        return $this->status === self::STATUS_COMPLETE;
    }

    public function hasFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /**
     * A value out of the result, by dot path.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->result;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->result;
    }
}
