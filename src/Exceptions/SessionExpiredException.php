<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * The browser session is gone — closed, or reaped for being idle.
 *
 * Recoverable: spawn a fresh one. Distinct from AuthenticationException, which
 * would mean the session belongs to somebody else.
 */
final class SessionExpiredException extends BridgeException {}
