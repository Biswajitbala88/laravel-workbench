<?php

namespace App\Support;

use Illuminate\Database\DetectsConcurrencyErrors;
use Throwable;

/**
 * Public wrapper around Laravel's deadlock / serialization-failure detector
 * (the same check DB::transaction() uses to decide whether to retry).
 */
class ConcurrencyErrors
{
    use DetectsConcurrencyErrors;

    public function is(Throwable $e): bool
    {
        return $this->causedByConcurrencyError($e);
    }
}
