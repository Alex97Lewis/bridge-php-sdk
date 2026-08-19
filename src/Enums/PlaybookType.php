<?php

declare(strict_types=1);

namespace SystemsX\Bridge\Enums;

/**
 * The kinds of playbook Bridge can run for a provider.
 *
 * Mirrors App\Enums\PlaybookType on the Bridge side. The values are the wire
 * contract, so the SDK's contract test asserts them against the manifest's
 * playbook registry rather than trusting them.
 */
enum PlaybookType: string
{
    case Booking = 'booking';

    case Search = 'search';

    case Schema = 'schema';
}
