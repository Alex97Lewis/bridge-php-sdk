<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

use RuntimeException;

/**
 * Base for everything the SDK throws, so a caller can catch the whole surface
 * with one class and still narrow when it wants to.
 */
class BridgeException extends RuntimeException {}
