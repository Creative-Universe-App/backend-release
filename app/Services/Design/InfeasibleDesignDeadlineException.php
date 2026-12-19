<?php

namespace App\Services\Design;

use RuntimeException;

final class InfeasibleDesignDeadlineException extends RuntimeException
{
    public function __construct(public readonly ?string $earliestDate)
    {
        parent::__construct('The requested deadline cannot be met.');
    }
}
