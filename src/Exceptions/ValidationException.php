<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * Bridge refused the request payload.
 *
 * Bridge emits two different validation envelopes — a flat list of strings from
 * the booking and search endpoints, and Laravel's field-keyed shape elsewhere —
 * so both are normalised into $errors here. See ErrorTranslator.
 */
final class ValidationException extends BridgeException
{
    /**
     * @param  array<string, list<string>>  $errors  Field-keyed messages. Messages
     *                                               that arrived without a field are
     *                                               keyed under '_'.
     */
    public function __construct(
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Every message, field or not, flattened for logging.
     *
     * @return list<string>
     */
    public function messages(): array
    {
        $messages = [];

        foreach ($this->errors as $fieldMessages) {
            foreach ($fieldMessages as $message) {
                $messages[] = $message;
            }
        }

        return $messages;
    }
}
