<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Sufra;

use RuntimeException;

/** Sufra answered but said no (unknown phone, too many points). The message is Sufra's own, safe to show. */
final class SufraRefused extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
