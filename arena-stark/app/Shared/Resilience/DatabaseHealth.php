<?php

namespace App\Shared\Resilience;

use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * "MySQL fora?" — distingue queda do banco (conexão recusada, DNS, timeout) de
 * erro de SQL comum. Só a queda vira modo degradado; bug de SQL continua sendo 500.
 */
class DatabaseHealth
{
    public static function isConnectionFailure(Throwable $e): bool
    {
        return $e instanceof QueryException
            && app(LostConnectionDetector::class)->causedByLostConnection($e);
    }
}
