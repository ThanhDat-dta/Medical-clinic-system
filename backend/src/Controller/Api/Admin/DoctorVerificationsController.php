<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\PrivateFileStorageService;
use Cake\Event\EventInterface;
use Cake\Core\Configure;
use App\Service\AuditLogger;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\TransactionalAuditWriter;
use Cake\Database\Connection;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use RuntimeException;
use Throwable;

/**
 * "Xác nhận thông tin" - admin duyệt/từ chối hồ sơ bằng cấp/chứng chỉ bác sĩ
 * gửi lên (bảng doctor_qualifications, cột verified_status).
 */
class DoctorVerificationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $status = $this->request->getQuery('status', 'pending');
        if (!in_array($status, ['pending', 'verified', 'rejected', 'all'], true)) {
            return $this->respondError('Trạng thái xác minh không hợp lệ.', 422);
        }
        $query = $this->fetchTable('DoctorQualifications')->find()
            ->contain(['Doctors.DoctorProfiles', 'Doctors.Specialties'])
            ->order(['DoctorQualifications.id' => 'DESC']);

        if ($status !== 'all') {
            $query->where(['verified_status' => $status]);
        }

        $qualifications = [];
        foreach ($query->all() as $qualification) {
            $qualificationData = $qualification->toArray();
            $qualificationData['has_certificate_file'] = (bool)$qualification->certificate_file;
            unset($qualificationData['certificate_file']);
            $qualifications[] = $qualificationData;
        }

        return $this->respond(['qualifications' => $qualifications]);
    }

    public function document($id)
    {
        $qualification = $this->fetchTable('DoctorQualifications')->get($id);
        if (!$qualification->certificate_file) {
            return $this->respondError('Hồ sơ này chưa có tệp bằng cấp/giấy phép.', 404);
        }

        return $this->respond([
            'url' => (new PrivateFileStorageService())->signedUrl((string)$qualification->certificate_file),
        ]);
    }

    public function documentContent($id)
    {
        $qualification = $this->fetchTable('DoctorQualifications')->get($id);

        if (!$qualification->certificate_file) {
            $this->logSensitiveAccess(
                'download_doctor_qualification_document',
                'DoctorQualification',
                (int)$qualification->id,
                false
            );

            return $this->respondError(
                'Hồ sơ này chưa có tệp bằng cấp/giấy phép.',
                404
            );
        }

        $this->logSensitiveAccess(
            'download_doctor_qualification_document',
            'DoctorQualification',
            (int)$qualification->id,
            true
        );

        $maxSizeMb = (int)Configure::read('Storage.maxFileSizeMb', 30);
        $maxBytes = min($maxSizeMb, 10) * 1024 * 1024;

        if ($maxBytes < 1) {
            return $this->respondError(
                'Cấu hình giới hạn file không hợp lệ.',
                503
            );
        }

        try {
            $file = (new PrivateFileStorageService())->read(
                (string)$qualification->certificate_file,
                [
                    'application/pdf',
                    'image/jpeg',
                    'image/png',
                    'image/webp',
                ],
                $maxBytes
            );
        } catch (\Throwable $exception) {
            \Cake\Log\Log::error(
                'Unable to read doctor qualification document: ' .
                $exception->getMessage()
            );

            return $this->respondError(
                'Không thể đọc tài liệu xác minh.',
                500
            );
        }

        $filename = sprintf(
            'doctor-qualification-%d.%s',
            (int)$qualification->id,
            $file['extension']
        );

        $this->response = $this->response
            ->withType($file['mime_type'])
            ->withHeader('Content-Length', (string)$file['size_bytes'])
            ->withHeader('Content-Disposition', 'inline; filename="' . $filename . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withStringBody($file['contents']);

        return $this->response;
    }

    public function approve($id)
    {
        $qualificationId = filter_var(
            $id,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($qualificationId === false) {
            return $this->respondError('ID hồ sơ không hợp lệ.', 400);
        }

        return $this->reviewQualification(
            $qualificationId,
            'verified',
            null
        );
    }

    public function reject($id)
    {
        $qualificationId = filter_var(
            $id,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($qualificationId === false) {
            return $this->respondError('ID hồ sơ không hợp lệ.', 400);
        }

        $reason = $this->request->getData('reason');

        if (!is_string($reason) || trim($reason) === '') {
            return $this->respondError(
                'Vui lòng nhập lý do từ chối.',
                422
            );
        }

        return $this->reviewQualification(
            $qualificationId,
            'rejected',
            trim($reason)
        );
    }

    private function reviewQualification(
        int $id,
        string $decision,
        ?string $reason
    ) {
        if ($id < 1) {
            return $this->respondError('ID hồ sơ không hợp lệ.', 400);
        }

        $table = $this->fetchTable('DoctorQualifications');
        $reviewsTable = $this->fetchTable('DoctorQualificationReviews');
        $connection = $table->getConnection();

        if ($reviewsTable->getConnection() !== $connection) {
            Log::error('Doctor qualification review connection mismatch.');

            return $this->respondError(
                'Không thể xử lý yêu cầu xác minh.',
                503
            );
        }

        try {
            $result = $this->reviewTransaction(
                $connection,
                function (TransactionalAuditWriter $audit) use (
                    $table,
                    $reviewsTable,
                    $connection,
                    $id,
                    $decision,
                    $reason
                ) {
                    $row = $connection->execute(
                        'SELECT id FROM doctor_qualifications WHERE id = :id FOR UPDATE',
                        ['id' => $id]
                    )->fetch('assoc');

                    if (!$row) {
                        return 'missing';
                    }

                    $qualification = $table->get($row['id']);

                    if ($qualification->verified_status !== 'pending') {
                        return 'conflict';
                    }

                    if (
                        $decision === 'verified'
                        && !$qualification->certificate_file
                    ) {
                        return 'missing_document';
                    }

                    $reviewerId = $this->currentUserId();

                    $qualification->verified_status = $decision;

                    $audit->assertActive($connection);

                    $table->saveOrFail(
                        $qualification,
                        ['atomic' => false]
                    );

                    $review = $reviewsTable->newEntity([
                        'qualification_id' => (int)$qualification->id,
                        'reviewer_id' => $reviewerId,
                        'decision' => $decision,
                        'reason' => $reason,
                        'reviewed_at' => FrozenTime::now(),
                    ]);

                    $reviewsTable->saveOrFail(
                        $review,
                        ['atomic' => false]
                    );

                    $audit->log(
                        $connection,
                        $reviewerId,
                        $decision === 'verified'
                            ? 'approve_doctor_qualification'
                            : 'reject_doctor_qualification',
                        'DoctorQualification',
                        (int)$qualification->id,
                        [
                            'decision' => $decision,
                            'review_id' => (int)$review->id,
                        ],
                        $this->request->clientIp()
                    );

                    return 'updated';
                }
            );
        } catch (ClinicTransactionOutcomeException $exception) {
            $this->logReviewFailure($exception);
            $this->respondTransactionOutcome($exception);

            return null;
        }

        if ($result === 'missing') {
            return $this->respondError('Không tìm thấy hồ sơ.', 404);
        }

        if ($result === 'conflict') {
            return $this->respondError(
                'Hồ sơ đã được xử lý; chỉ hồ sơ đang chờ mới được duyệt.',
                409
            );
        }

        if ($result === 'missing_document') {
            return $this->respondError(
                'Chưa thể xác minh khi chưa có bản scan hoặc ảnh bằng cấp/giấy phép.',
                422
            );
        }

        return $this->respond([
            'message' => $decision === 'verified'
                ? 'Đã xác nhận hồ sơ bác sĩ.'
                : 'Đã từ chối hồ sơ.',
        ]);
    }

    private function reviewTransaction(
        Connection $connection,
        callable $callback
    ): mixed {
        try {
            $logger = new AuditLogger();
            $logger->setTableLocator($this->getTableLocator());

            $audit = $logger->forTransaction($connection);
            $driver = $connection->getWriteDriver();
        } catch (Throwable $failure) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                'AUDIT_INITIALIZATION_FAILED',
                $failure
            );
        }

        try {
            $connectionActive = $connection->inTransaction();
            $driverActive = $driver->inTransaction();
        } catch (Throwable $failure) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::CONNECTION_UNUSABLE,
                'TRANSACTION_STATE_UNAVAILABLE',
                $failure
            );
        }

        if ($connectionActive || $driverActive) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::CONNECTION_UNUSABLE,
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
            if (
                !$connection->commit()
                || $driver->inTransaction()
                || $connection->inTransaction()
            ) {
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
                'Doctor qualification review rollback failed: cause=%s',
                $exception::class
            ));

            return false;
        }
    }

    private function logReviewFailure(
        ClinicTransactionOutcomeException $exception
    ): void {
        $cause = $exception->getPrevious();

        Log::error(sprintf(
            'Doctor qualification review transaction failed: outcome=%s cause=%s',
            $exception->outcome,
            $cause ? $cause::class : $exception::class
        ));
    }
}
