<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * Bridge could not be reached, or answered with something that was not JSON.
 * A connection refused, a DNS failure, a 502 from a proxy in front of Bridge.
 */
final class TransportException extends BridgeException {}
