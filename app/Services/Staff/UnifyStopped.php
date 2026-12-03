<?php

declare(strict_types=1);

namespace App\Services\Staff;

use RuntimeException;

/** The account unification found something only the owner can settle; nothing was changed. Reasons carry counts and group numbers only. */
final class UnifyStopped extends RuntimeException
{
    /** @param  list<string>  $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('Stopped: '.implode('; ', $reasons));
    }
}
