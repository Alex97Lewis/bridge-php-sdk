<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Http;

use Illuminate\Http\Client\Response;
use SystemsX\Bridge\Exceptions\AuthenticationException;
use SystemsX\Bridge\Exceptions\BridgeException;
use SystemsX\Bridge\Exceptions\SessionExpiredException;
use SystemsX\Bridge\Exceptions\TooManySessionsException;
use SystemsX\Bridge\Exceptions\TransportException;
use SystemsX\Bridge\Exceptions\ValidationException;

/**
 * Turns a failed Bridge response into a typed exception.
 *
 * Bridge emits two different validation envelopes and this is the one place that
 * knows it:
 *
 *   flat     {"errors": ["Booking reference has been attempted ...", ...]}
 *            — StoreBookingRequest::failedValidation() and the booking/search
 *              controllers' ValidationException catch.
 *   keyed    {"message": "...", "errors": {"field": ["..."]}}
 *            — Laravel's default, which /external/v1 emits and which FindBookingRequest
 *              already emitted on the older routes.
 *
 * Both normalise to a field-keyed array; messages that arrived without a field
 * are keyed under '_'.
 */
final readonly class ErrorTranslator
{
    /**
     * Bridge's deliberate one-hour refusal of a reference already attempted with
     * credentials known to be wrong. Retrying it is the thing it exists to stop,
     * so it is recognised here and marked as not-retryable for callers that
     * inspect the exception.
     */
    public const string REPEATED_CREDENTIALS = 'attempted with the same incorrect credentials';

    public static function throw(Response $response, string $path): never
    {
        $status = $response->status();
        $body = self::decode($response);

        throw match (true) {
            $status === 401, $status === 403 => new AuthenticationException(
                self::message($body) ?? 'Bridge rejected the API key.',
            ),
            $status === 404 => new BridgeException(
                self::message($body) ?? "Bridge has nothing at [{$path}].",
            ),
            $status === 410 => new SessionExpiredException(
                self::message($body) ?? 'That browser session is no longer available.',
            ),
            $status === 422 => self::validation($body),
            // Typed separately because it is the one refusal a caller can usually act on,
            // and its usual cause is a chain that threw and left its session open.
            $status === 429 => new TooManySessionsException(
                (self::message($body) ?? 'Too many requests.')
                .' Close browser sessions in a finally block so a failed chain does not hold one.',
            ),
            $status === 504 => new TransportException(
                self::message($body) ?? 'Bridge timed out waiting for the run to finish.',
            ),
            $status >= 500 => new TransportException(sprintf(
                'Bridge failed on [%s] with %d: %s',
                $path,
                $status,
                self::message($body) ?? 'no message',
            )),
            default => new BridgeException(sprintf(
                'Bridge answered [%s] with an unexpected %d: %s',
                $path,
                $status,
                self::message($body) ?? 'no message',
            )),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function validation(array $body): ValidationException
    {
        $errors = [];
        $raw = $body['errors'] ?? [];

        if (is_array($raw)) {
            foreach ($raw as $field => $messages) {
                // A flat list arrives with integer keys; there is no field to
                // attribute those to, so they collect under '_'.
                $key = is_int($field) ? '_' : (string) $field;

                foreach ((array) $messages as $message) {
                    if (is_scalar($message)) {
                        $errors[$key][] = (string) $message;
                    }
                }
            }
        }

        $message = self::message($body)
            ?? ($errors === [] ? 'Bridge refused the request.' : reset($errors)[0]);

        return new ValidationException($message, $errors);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function message(array $body): ?string
    {
        foreach (['message', 'error'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && $body[$key] !== '') {
                return $body[$key];
            }
        }

        return null;
    }

    /**
     * A 5xx from a proxy in front of Bridge is HTML, not JSON, so a failure to
     * decode is expected here rather than exceptional.
     *
     * @return array<string, mixed>
     */
    private static function decode(Response $response): array
    {
        $body = $response->json();

        return is_array($body) ? $body : [];
    }
}
