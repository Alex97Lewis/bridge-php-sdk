<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * This API key already holds as many browsers as it is allowed.
 *
 * Typed separately because it is the one refusal a caller can usually do something about,
 * and because it has a specific cause worth naming: a chain that threw part-way leaves its
 * session open, and with the default allowance of one that blocks the next spawn until
 * Bridge reaps it.
 *
 * Close in a `finally`:
 *
 *     $browser = null;
 *
 *     try {
 *         $browser = bridge()->spawn();
 *         // ...
 *     } finally {
 *         $browser?->close();
 *     }
 */
final class TooManySessionsException extends BridgeException {}
