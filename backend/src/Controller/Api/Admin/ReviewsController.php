<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Connection;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use RuntimeException;
use Throwable;

class ReviewsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $table = $this->fetchTable('ClinicReviews');
        $reviews = $table->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Appointments.Specialties'])
            ->where(['ClinicReviews.status' => 'pending'])
            ->order(['ClinicReviews.created_at' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['reviews' => $reviews]);
    }

    public function approve($id)
    {
        return $this->moderate((int)$id, 'approved');
    }

    public function reject($id)
    {
        return $this->moderate((int)$id, 'rejected');
    }

    private function rollbackReviewTransaction(Connection $connection): bool
    {
        try {
            $driver = $connection->getWriteDriver();

            $connectionActive = $connection->inTransaction();
            $driverActive = $driver->inTransaction();

            // Không xác nhận được rollback nếu cả hai đã inactive.
            if (!$connectionActive && !$driverActive) {
                return false;
            }

            $rolledBack = $connection->rollback();

            return $rolledBack
                && !$connection->inTransaction()
                && !$driver->inTransaction();
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Clinic review rollback failed: cause=%s',
                $exception::class
            ));

            return false;
        }
    }

    private function moderate(int $id, string $status)
    {
        $table = $this->fetchTable('ClinicReviews');
        $connection = $table->getConnection();
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);
        $driver = $connection->getWriteDriver();

        try {
            $connectionActive = $connection->inTransaction();
            $driverActive = $driver->inTransaction();

            if ($connectionActive || $driverActive) {
                $this->respondTransactionOutcome(
                    new ClinicTransactionOutcomeException(
                        ClinicTransactionOutcomeException::BEGIN_FAILED,
                        'TRANSACTION_ALREADY_ACTIVE'
                    )
                );
                return;
            }
        } catch (Throwable $failure) {
            Log::error(sprintf(
                'Clinic review transaction state check failed: cause=%s',
                $failure::class
            ));

            $this->respondTransactionOutcome(
                new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    $failure
                )
            );
            return;
        }

        try {
            $connection->begin();

            if (!$connection->inTransaction() || !$driver->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            $connectionActive = true;
            $driverActive = true;

            try {
                $connectionActive = $connection->inTransaction();
                $driverActive = $driver->inTransaction();
            } catch (Throwable) {
                // Không xác định được trạng thái: xử lý thận trọng.
            }

            if (!$connectionActive && !$driverActive) {
                $outcome = ClinicTransactionOutcomeException::BEGIN_FAILED;
            } else {
                $outcome = $this->rollbackReviewTransaction($connection)
                    ? ClinicTransactionOutcomeException::ROLLED_BACK
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN;
            }

            Log::error(sprintf(
                'Clinic review transaction begin failed: cause=%s',
                $failure::class
            ));

            $this->respondTransactionOutcome(
                new ClinicTransactionOutcomeException(
                    $outcome,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    $failure
                )
            );
            return;
        }

        try {
            $audit->assertActive($connection);
            $row = $connection->execute(
                'SELECT id, status FROM clinic_reviews WHERE id = :id FOR UPDATE',
                ['id' => $id]
            )->fetch('assoc');
            $review = null;
            if ($row && $row['status'] === 'pending') {
                $review = $table->get($row['id']);
                $review->status = $status;
                $review->moderated_by = $this->currentUserId();
                $review->moderated_at = FrozenTime::now();
                $audit->assertActive($connection);
                if ($table->getConnection() !== $connection) {
                    throw new RuntimeException('REVIEW_CONNECTION_MISMATCH');
                }
                $table->saveOrFail($review, ['atomic' => false]);
                $audit->log(
                    $connection,
                    $this->currentUserId(),
                    $status === 'approved' ? 'approve_clinic_review' : 'reject_clinic_review',
                    'ClinicReview',
                    (int)$review->id,
                    [],
                    null
                );
            }
            $audit->assertActive($connection);
        } catch (Throwable $failure) {
            $rolledBack = $this->rollbackReviewTransaction($connection);

            $outcome = $rolledBack
                ? ClinicTransactionOutcomeException::ROLLED_BACK
                : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN;

            Log::error(sprintf(
                'Clinic review transaction failed: cause=%s',
                $failure::class
            ));

            $this->respondTransactionOutcome(
                new ClinicTransactionOutcomeException(
                    $outcome,
                    $outcome,
                    $failure
                )
            );
            return;
        }

        try {
            if (!$connection->commit() || $connection->inTransaction() || $driver->inTransaction()) {
                throw new RuntimeException('COMMIT_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            Log::error(sprintf('Clinic review commit not confirmed: cause=%s', $failure::class));
            $this->respondTransactionOutcome(new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure
            ));
            return;
        }

        if (!$row) {
            throw new RecordNotFoundException();
        }
        if ($review === null) {
            return $this->respondError('Đánh giá này đã được xử lý trước đó.', 409);
        }

        return $this->respond([
            'review' => $review,
            'message' => $status === 'approved' ? 'Đã duyệt đánh giá.' : 'Đã từ chối đánh giá.',
        ]);
    }
}
