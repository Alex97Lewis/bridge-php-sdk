<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Exceptions;

/**
 * Bridge is speaking a major API version this SDK does not know.
 *
 * Thrown eagerly, on the version header or the manifest, so the failure names
 * the real problem instead of surfacing as a missing key three layers down.
 */
final class ApiVersionMismatchException extends BridgeException
{
    public function __construct(public readonly int $serverVersion, public readonly int $sdkVersion)
    {
        parent::__construct(sprintf(
            'This Bridge speaks API version %d; this SDK understands version %d. Upgrade systemsxteam/bridge-php-sdk.',
            $serverVersion,
            $sdkVersion,
        ));
    }
}
