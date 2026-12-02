<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\TransactionalAuditWriter;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use Cake\ORM\Table;
use RuntimeException;
use Throwable;

/**
 * "Xác nhận ca làm việc" - admin duyệt/từ chối các ca làm việc bác sĩ tự
 * đăng ký thêm. Các dòng cùng bác sĩ + đăng ký cùng ngày được nhóm lại
 * thành 1 "đợt đăng ký" để duyệt/từ chối hàng loạt cho tiện.
 */
class ScheduleRequestsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $schedulesTable = $this->fetchTable('DoctorSchedules');
        $rows = $schedulesTable->find()
            ->contain(['Doctors.DoctorProfiles', 'Doctors.Specialties'])
            ->where(['DoctorSchedules.status' => 'pending'])
            ->order(['DoctorSchedules.created_at' => 'DESC'])
            ->all()
            ->toArray();

        // Nhóm theo bác sĩ + ngày đăng ký (theo yêu cầu: 1 đợt đăng ký = các
        // dòng cùng bác sĩ nộp trong cùng 1 ngày).
        $groups = [];
        foreach ($rows as $row) {
            $groupKey = $row->doctor_id . '_' . $row->created_at->format('Y-m-d');
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'group_key' => $groupKey,
                    'doctor_id' => $row->doctor_id,
                    'doctor' => $row->doctor,
                    'submitted_date' => $row->created_at->format('Y-m-d'),
                    'note' => $row->doctor_note,
                    'rows' => [],
                ];
            }
            $groups[$groupKey]['rows'][] = $row;
        }

        return $this->respond(['requests' => array_values($groups)]);
    }

    public function approve($id)
    {
        $this->reviewOne($id, 'approved', 'Đã duyệt ca làm việc.');
    }

    public function reject($id)
    {
        $this->reviewOne($id, 'rejected', 'Đã từ chối ca làm việc.');
    }

    /** Duyệt toàn bộ các dòng trong 1 đợt đăng ký (cùng bác sĩ + cùng ngày nộp) */
    public function approveAll()
    {
        $this->reviewBatch('approved', 'Đã duyệt toàn bộ đợt đăng ký ca làm việc.');
    }

    public function rejectAll()
    {
        $this->reviewBatch('rejected', 'Đã từ chối toàn bộ đợt đăng ký ca làm việc.');
    }

    private function reviewOne($id, string $status, string $message): void
    {
        $table = $this->fetchTable('DoctorSchedules');
        $connection = $table->getConnection();

        try {
            $result = $this->reviewTransaction($connection, function (TransactionalAuditWriter $audit) use ($table, $connection, $id, $status) {
                $row = $connection->execute(
                    'SELECT id FROM doctor_schedules WHERE id = :id FOR UPDATE',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$row) {
                    return 'missing';
                }

                $schedule = $table->get($row['id']);
                if ($schedule->status !== 'pending') {
                    return 'conflict';
                }
                $this->saveReview($table, $connection, $audit, $schedule, $status);

                return 'updated';
            });
        } catch (ClinicTransactionOutcomeException $exception) {
            $this->logReviewFailure($exception);
            $this->respondTransactionOutcome($exception);
            return;
        }

        if ($result === 'missing') {
            $this->respondError('Không tìm thấy ca làm việc.', 404);
        } elseif ($result === 'conflict') {
            $this->respondError('Ca làm việc đã được xử lý.', 409);
        } else {
            $this->respond(['message' => $message]);
        }
    }

    private function reviewBatch(string $status, string $message): void
    {
        $doctorIdInput = $this->request->getData('doctor_id');
        $date = $this->request->getData('submitted_date');

        $doctorId = filter_var(
            $doctorIdInput,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $dateObject = is_string($date)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date)
            : false;

        $dateErrors = \DateTimeImmutable::getLastErrors();

        if (
            $doctorId === false
            || $dateObject === false
            || $dateObject->format('Y-m-d') !== $date
            || ($dateErrors !== false && (
                $dateErrors['warning_count'] > 0
                || $dateErrors['error_count'] > 0
            ))
        ) {
            $this->respondError(
                'Dữ liệu bác sĩ hoặc ngày gửi yêu cầu không hợp lệ.',
                400
            );
            return;
        }

        $doctorId = (int)$doctorId;
        $table = $this->fetchTable('DoctorSchedules');
        $connection = $table->getConnection();

        try {
            $this->reviewTransaction($connection, function (TransactionalAuditWriter $audit) use ($table, $connection, $doctorId, $date, $status) {
                $rows = $connection->execute(
                    "SELECT id FROM doctor_schedules WHERE doctor_id = :doctor_id AND status = 'pending' AND DATE(created_at) = :submitted_date ORDER BY id ASC FOR UPDATE",
                    ['doctor_id' => $doctorId, 'submitted_date' => $date]
                )->fetchAll('assoc');

                foreach ($rows as $row) {
                    $schedule = $table->get($row['id']);
                    if ($schedule->status === 'pending') {
                        $this->saveReview($table, $connection, $audit, $schedule, $status);
                    }
                }

                return true;
            });
        } catch (ClinicTransactionOutcomeException $exception) {
            $this->logReviewFailure($exception);
            $this->respondTransactionOutcome($exception);
            return;
        }

        $this->respond(['message' => $message]);
    }

    private function saveReview(
        Table $table,
        Connection $connection,
        TransactionalAuditWriter $audit,
        \Cake\Datasource\EntityInterface $schedule,
        string $status
    ): void {
        $audit->assertActive($connection);
        $schedule->set('status', $status);
        $schedule->set('reviewed_at', FrozenTime::now());
        $schedule->set('reviewed_by', $this->currentUserId());
        $table->saveOrFail($schedule, ['atomic' => false]);
        $audit->log(
            $connection,
            $this->currentUserId(),
            $status === 'approved' ? 'approve_schedule' : 'reject_schedule',
            'DoctorSchedule',
            (int)$schedule->get('id'),
            ['doctor_id' => $schedule->get('doctor_id')],
            $this->request->clientIp()
        );
    }

    private function reviewTransaction(Connection $connection, callable $callback): mixed
    {
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);
        $driver = $connection->getWriteDriver();
        if ($connection->inTransaction() || $driver->inTransaction()) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                'TRANSACTION_ALREADY_ACTIVE'
            );
        }

        try {
            $connection->begin();
            if (!$connection->inTransaction() || !$driver->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            try {
                $active = $connection->inTransaction() || $driver->inTransaction();
            } catch (Throwable) {
                $active = true;
            }

            if (!$active) {
                throw new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    $failure
                );
            }

            $rolledBack = $this->rollbackReview($connection);

            throw new ClinicTransactionOutcomeException(
                $rolledBack
                    ? ClinicTransactionOutcomeException::ROLLED_BACK
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                $failure
            );
        }

        try {
            $audit->assertActive($connection);
            $result = $callback($audit);
            $audit->assertActive($connection);
        } catch (Throwable $failure) {
            $rolledBack = $this->rollbackReview($connection);

            throw new ClinicTransactionOutcomeException(
                $rolledBack
                    ? ClinicTransactionOutcomeException::ROLLED_BACK
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure->getMessage() !== ''
                    ? $failure->getMessage()
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure
            );
        }

        try {
            if (!$connection->commit() || $driver->inTransaction() || $connection->inTransaction()) {
                throw new RuntimeException('COMMIT_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure
            );
        }

        return $result;
    }

    private function rollbackReview(Connection $connection): bool
    {
        try {
            $driver = $connection->getWriteDriver();

            $connectionActive = $connection->inTransaction();
            $driverActive = $driver->inTransaction();

            if (!$connectionActive && !$driverActive) {
                return false;
            }

            $rolledBack = $connection->rollback();

            return $rolledBack
                && !$connection->inTransaction()
                && !$driver->inTransaction();
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Schedule review rollback failed: cause=%s',
                $exception::class
            ));

            return false;
        }
    }

    private function logReviewFailure(ClinicTransactionOutcomeException $exception): void
    {
        $cause = $exception->getPrevious();
        Log::error(sprintf(
            'Schedule review transaction failed: outcome=%s cause=%s',
            $exception->outcome,
            $cause ? $cause::class : $exception::class
        ));
    }
}
