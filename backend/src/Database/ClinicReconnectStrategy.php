<?php
declare(strict_types=1);

namespace App\Database;

use Exception;
use Cake\Database\Retry\ReconnectStrategy;

final class ClinicReconnectStrategy extends ReconnectStrategy
{
    public function shouldRetry(Exception $exception, int $retryCount): bool
    {
        // Database operations may have reached PostgreSQL before
        // the connection failure became visible to the application.
        // Never replay an operation with an unknown execution outcome.
        return false;
    }
}
