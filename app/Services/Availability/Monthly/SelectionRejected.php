<?php

namespace App\Services\Availability\Monthly;

use RuntimeException;

/** Rolls back a just-inserted selection (savepoint) when the month's report is not backed by that capture. */
final class SelectionRejected extends RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct($problems === [] ? 'Simulación.' : implode(' ', $problems));
    }
}
