<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use Cake\Database\Exception\NestedTransactionRollbackException;
use LogicException;
use RuntimeException;
use Throwable;

final class ScheduleTransaction
{
    public static function run(Connection $connection, callable $callback): mixed
    {
        try {
            $connection->begin();
        } catch (Throwable $beginFailure) {
            throw new LogicException(
                'SCHEDULE_TRANSACTION_BEGIN_FAILED',
                0,
                $beginFailure
            );
        }

        try {
            $result = $callback($connection);
        } catch (Throwable $callbackFailure) {
            self::rollbackOrFail(
                $connection,
                $callbackFailure instanceof LogicException
                    && $callbackFailure->getMessage() === 'SCHEDULE_AUDIT_FAILED'
                    ? 'SCHEDULE_AUDIT_ROLLBACK_FAILED'
                    : 'SCHEDULE_TRANSACTION_ROLLBACK_FAILED'
            );

            throw $callbackFailure;
        }

        if ($result === false) {
            self::rollbackOrFail(
                $connection,
                'SCHEDULE_TRANSACTION_ROLLBACK_FAILED'
            );

            return false;
        }

        try {
            $committed = $connection->commit();
        } catch (NestedTransactionRollbackException $exception) {
            self::rollbackOrFail(
                $connection,
                'SCHEDULE_TRANSACTION_ROLLBACK_FAILED'
            );

            throw $exception;
        } catch (Throwable $commitFailure) {
            throw new LogicException(
                'SCHEDULE_TRANSACTION_COMMIT_FAILED',
                0,
                $commitFailure
            );
        }

        if ($committed !== true) {
            throw new LogicException(
                'SCHEDULE_TRANSACTION_COMMIT_FAILED',
                0,
                new RuntimeException('SCHEDULE_COMMIT_NOT_CONFIRMED')
            );
        }

        return $result;
    }

    private static function rollbackOrFail(
        Connection $connection,
        string $failureCode
    ): void {
        try {
            if ($connection->rollback(false) === true) {
                return;
            }

            throw new RuntimeException('SCHEDULE_ROLLBACK_NOT_CONFIRMED');
        } catch (Throwable $rollbackFailure) {
            throw new LogicException($failureCode, 0, $rollbackFailure);
        }
    }
}
