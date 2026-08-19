<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Data;

use SystemsX\Bridge\Enums\PlaybookType;

/**
 * What the Bridge on the other end can do, as it describes itself.
 *
 * Fetched from GET /external/v1/manifest, which assembles it from the playbook
 * registry and the provider table rather than from anything hand-maintained. That
 * is what makes it usable as a contract: it cannot describe a Bridge that does not
 * exist.
 *
 * Two halves with different stability. `apiVersion` and `playbooks` come from
 * code and are identical in every environment, so the package's contract test
 * pins them against a committed snapshot. `providers` and `limits` are read from
 * a database and from settings, so they differ per environment by design and only
 * their shape can be pinned.
 */
final readonly class Manifest
{
    /**
     * @param  array<string, list<string>>  $playbooks  Playbook type to the provider shortnames offering it.
     * @param  array<string, array{playbooks?: list<string>, booking_fields?: array<string, array{required?: bool}>}>  $providers
     * @param  array<string, int>  $limits
     */
    public function __construct(
        public int $apiVersion,
        public array $playbooks = [],
        public array $providers = [],
        public array $limits = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        /** @var array<string, list<string>> $playbooks */
        $playbooks = is_array($payload['playbooks'] ?? null) ? $payload['playbooks'] : [];

        /** @var array<string, array{playbooks?: list<string>, booking_fields?: array<string, array{required?: bool}>}> $providers */
        $providers = is_array($payload['providers'] ?? null) ? $payload['providers'] : [];

        /** @var array<string, int> $limits */
        $limits = is_array($payload['limits'] ?? null) ? $payload['limits'] : [];

        return new self(
            apiVersion: (int) ($payload['api_version'] ?? 0),
            playbooks: $playbooks,
            providers: $providers,
            limits: $limits,
        );
    }

    /**
     * Whether this Bridge can run that kind of playbook for that provider.
     *
     * Answered from the code registry rather than the provider table, because the
     * registry is what actually resolves a playbook class — a provider row can
     * declare a playbook the registry has never heard of.
     */
    public function canRun(string $provider, PlaybookType $playbookType): bool
    {
        return in_array($provider, $this->playbooks[$playbookType->value] ?? [], true);
    }

    /**
     * The provider shortnames offering a kind of playbook.
     *
     * @return list<string>
     */
    public function providersFor(PlaybookType $playbookType): array
    {
        return $this->playbooks[$playbookType->value] ?? [];
    }

    /**
     * The extra booking fields a provider insists on, beyond credentials.
     *
     * @return list<string>
     */
    public function requiredBookingFields(string $provider): array
    {
        $required = [];

        foreach ($this->providers[$provider]['booking_fields'] ?? [] as $field => $config) {
            if (($config['required'] ?? false) === true) {
                $required[] = (string) $field;
            }
        }

        return $required;
    }

    public function limit(string $name, int $default = 0): int
    {
        return $this->limits[$name] ?? $default;
    }
}
