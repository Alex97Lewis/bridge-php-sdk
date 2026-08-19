<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Data;

use SystemsX\Bridge\Exceptions\ValidationException;

/**
 * What to ask a provider for.
 *
 * A value object rather than a loose array so a typo is a static error instead of
 * a 422, and so the credential fields are named once. `fields` carries whatever
 * else a particular provider wants — the manifest says which, per provider, and
 * {@see validateAgainst()} checks them before a round trip is spent.
 *
 * Deliberately not Bridge's own ProviderBookingRequestData. That class resolves
 * its rules through the Provider model, so it cannot leave the server. This holds
 * the same field names and nothing else.
 */
final readonly class BookingRequest
{
    /**
     * @param  array<string, mixed>  $fields  Provider-specific extras, e.g. jet2's
     *                                        lastName and dateOfBirth.
     */
    public function __construct(
        public string $bookingReference,
        public ?string $username = null,
        public ?string $password = null,
        public ?string $emailAddress = null,
        public array $fields = [],
        public ?string $returnUrl = null,
        public ?string $organisationName = null,
        public ?string $agentName = null,
    ) {}

    /**
     * Build from a loose array, so a caller holding request input does not have to
     * unpack it by hand.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function from(array $attributes): self
    {
        $known = [
            'bookingReference', 'username', 'password', 'emailAddress',
            'fields', 'returnUrl', 'organisationName', 'agentName',
        ];

        return new self(
            bookingReference: (string) ($attributes['bookingReference'] ?? ''),
            username: self::stringOrNull($attributes['username'] ?? null),
            password: self::stringOrNull($attributes['password'] ?? null),
            emailAddress: self::stringOrNull($attributes['emailAddress'] ?? null),
            // Anything not named above is taken as a provider field, so
            // BookingRequest::from(['bookingReference' => …, 'lastName' => 'Smith'])
            // does what it looks like it does.
            fields: [
                ...(array) ($attributes['fields'] ?? []),
                ...array_diff_key($attributes, array_flip($known)),
            ],
            returnUrl: self::stringOrNull($attributes['returnUrl'] ?? null),
            organisationName: self::stringOrNull($attributes['organisationName'] ?? null),
            agentName: self::stringOrNull($attributes['agentName'] ?? null),
        );
    }

    /**
     * Check this request against what the manifest says the provider needs.
     *
     * Client-side, and on purpose: the requirement comes from Bridge rather than
     * from a copy kept here, so a provider gaining a required field does not need
     * an SDK release. What it saves is a round trip and a run that would have been
     * opened only to be hard-failed.
     *
     * @throws ValidationException
     */
    public function validateAgainst(Manifest $manifest, string $provider): void
    {
        $errors = [];

        if ($this->bookingReference === '') {
            $errors['bookingReference'][] = 'A booking reference is required.';
        }

        if ($this->username === null && $this->emailAddress === null) {
            $errors['username'][] = 'Either a username or an email address is required.';
        }

        if ($this->password === null || $this->password === '') {
            $errors['password'][] = 'A password is required.';
        }

        foreach ($manifest->requiredBookingFields($provider) as $field) {
            if (! isset($this->fields[$field]) || $this->fields[$field] === '') {
                $errors["fields.{$field}"][] = "[{$provider}] requires the [{$field}] booking field.";
            }
        }

        if ($errors !== []) {
            throw new ValidationException(
                "This booking is not complete enough to send to [{$provider}].",
                $errors,
            );
        }
    }

    /**
     * The wire shape.
     *
     * Credentials go inside `bookingFields` because that is where Bridge's
     * ProviderBookingRequestData::prepareForPipeline() lifts them from, and
     * `type` rather than `provider` because that is what the endpoint validates.
     * Both are Bridge's names for things, kept here so a developer never sees
     * them.
     *
     * @return array<string, mixed>
     */
    public function toPayload(string $provider): array
    {
        return array_filter([
            'type' => $provider,
            'bookingReference' => $this->bookingReference,
            'bookingFields' => array_filter([
                ...$this->fields,
                'username' => $this->username,
                'password' => $this->password,
                'email_address' => $this->emailAddress,
            ], fn (mixed $value): bool => $value !== null),
            'returnUrl' => $this->returnUrl,
            'organisationName' => $this->organisationName,
            'agentName' => $this->agentName,
        ], fn (mixed $value): bool => $value !== null);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }
}
