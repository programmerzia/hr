<?php

namespace App\Domain\Maintenance;

use RuntimeException;

/** The go-live cleanup met rows it cannot remove or re-point without losing real data; nothing was changed. */
final class CleanupBlocked extends RuntimeException
{
    /** @param list<string> $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('Cleanup blocked: '.implode('; ', $reasons));
    }
}
