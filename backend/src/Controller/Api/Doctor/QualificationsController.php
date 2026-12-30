<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use App\Service\PrivateFileStorageService;
use App\Service\AuditLogger;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\TransactionalAuditWriter;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\Log\Log;
use RuntimeException;
use Throwable;

class QualificationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    public function index()
    {
        $doctor = $this->currentDoctor();

        $qualifications = $this->fetchTable('DoctorQualifications')->find()
            ->contain([
                'DoctorQualificationReviews' => function ($query) {
                    return $query->order([
                        'DoctorQualificationReviews.reviewed_at' => 'ASC',
                        'DoctorQualificationReviews.id' => 'ASC',
                    ]);
                },
            ])
            ->where(['DoctorQualifications.doctor_id' => $doctor->id])
            ->order(['DoctorQualifications.id' => 'DESC'])
            ->all();

        $items = [];
        foreach ($qualifications as $qualification) {
            $items[] = $this->publicQualificationData($qualification);
        }

        return $this->respond(['qualifications' => $items]);
    }

    public function add()
    {
        $doctor = $this->currentDoctor();
        $data = $this->request->getData();
        $fields = $this->validatedFields($data);
        if (isset($fields['error'])) {
            return $this->respondError($fields['error'], 422);
        }

        $file = $this->request->getUploadedFile('certificate');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError('Tải lên bản scan hoặc ảnh bằng cấp/giấy phép để gửi xác minh.', 422);
        }

        try {
            $uploaded = $this->storeCertificate($file, (int)$doctor->id);
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $table = $this->fetchTable('DoctorQualifications');
        $qualification = $table->newEntity([
            ...$fields,
            'doctor_id' => $doctor->id,
            'certificate_file' => $uploaded['storage_key'],
            'verified_status' => 'pending',
        ]);
        try {
            $table->saveOrFail($qualification);
        } catch (\Throwable $exception) {
            try {
                (new PrivateFileStorageService())->delete($uploaded['storage_key']);
            } catch (\Throwable $cleanupException) {
                \Cake\Log\Log::error('Unable to remove orphaned qualification file: ' . $cleanupException->getMessage());
            }
            throw $exception;
        }

        return $this->respond([
            'qualification' => $this->publicQualificationData($qualification),
        ], 201);
    }

    public function uploadDocument($id)
    {
        $qualificationId = filter_var(
            $id,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($qualificationId === false) {
            return $this->respondError('ID hồ sơ không hợp lệ.', 400);
        }

        $doctor = $this->currentDoctor();

        $file = $this->request->getUploadedFile('certificate');

        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError(
                'Chọn tệp bằng cấp/giấy phép hợp lệ.',
                422
            );
        }

        try {
            $uploaded = $this->storeCertificate($file, (int)$doctor->id);
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        try {
            $table = $this->fetchTable('DoctorQualifications');
            $connection = $table->getConnection();
        } catch (Throwable $exception) {
            $this->deleteUploadedCertificate($uploaded['storage_key']);

            Log::error(sprintf(
                'Unable to initialize doctor qualification resubmission: cause=%s',
                $exception::class
            ));

            return $this->respondError(
                'Không thể xử lý hồ sơ lúc này.',
                503
            );
        }

        try {
            $result = $this->reviewTransaction(
                $connection,
                function (TransactionalAuditWriter $audit) use (
                    $table,
                    $connection,
                    $qualificationId,
                    $doctor,
                    $uploaded
                ) {
                    $row = $connection->execute(
                        'SELECT id FROM doctor_qualifications
                        WHERE id = :id AND doctor_id = :doctor_id
                        FOR UPDATE',
                        [
                            'id' => $qualificationId,
                            'doctor_id' => (int)$doctor->id,
                        ]
                    )->fetch('assoc');

                    if (!$row) {
                        return ['status' => 'missing'];
                    }

                    $qualification = $table->get($row['id']);

                    if ($qualification->verified_status !== 'rejected') {
                        return ['status' => 'conflict'];
                    }

                    $oldStorageKey = $qualification->certificate_file;

                    $qualification->certificate_file = $uploaded['storage_key'];
                    $qualification->verified_status = 'pending';

                    $audit->assertActive($connection);

                    $table->saveOrFail(
                        $qualification,
                        ['atomic' => false]
                    );

                    $audit->log(
                        $connection,
                        $this->currentUserId(),
                        'resubmit_doctor_qualification',
                        'DoctorQualification',
                        (int)$qualification->id,
                        [
                            'previous_status' => 'rejected',
                            'new_status' => 'pending',
                        ],
                        $this->request->clientIp()
                    );

                    return [
                        'status' => 'updated',
                        'qualification' => $qualification,
                        'old_storage_key' => $oldStorageKey,
                    ];
                }
            );
        } catch (ClinicTransactionOutcomeException $exception) {
            $this->logReviewFailure($exception);

            if (in_array($exception->outcome, [
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                ClinicTransactionOutcomeException::ROLLED_BACK,
            ], true)) {
                $this->deleteUploadedCertificate($uploaded['storage_key']);
            }

            $this->respondTransactionOutcome($exception);
            return null;
        }

        if ($result['status'] !== 'updated') {
            $this->deleteUploadedCertificate($uploaded['storage_key']);

            if ($result['status'] === 'missing') {
                return $this->respondError('Không tìm thấy hồ sơ.', 404);
            }

            return $this->respondError(
                'Chỉ hồ sơ đã bị từ chối mới được thay tài liệu và gửi lại.',
                409
            );
        }

        if ($result['old_storage_key']) {
            try {
                (new PrivateFileStorageService())->delete(
                    (string)$result['old_storage_key']
                );
            } catch (Throwable $exception) {
                Log::error(sprintf(
                    'Unable to remove replaced qualification file: qualification_id=%d cause=%s',
                    (int)$result['qualification']->id,
                    $exception::class
                ));
            }
        }

        return $this->respond([
            'qualification' => $this->publicQualificationData(
                $result['qualification']
            ),
        ]);
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function storeCertificate($file, int $doctorId): array
    {
        $maxSizeMb = (int)Configure::read('Storage.maxFileSizeMb', 30);
        return (new PrivateFileStorageService())->upload(
            $file,
            sprintf('doctor-qualifications/%d', $doctorId),
            min($maxSizeMb, 10) * 1024 * 1024,
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp']
        );
    }

    private function validatedFields(array $data): array
    {
        $fields = [];
        foreach (['qualification_type', 'institution', 'title'] as $field) {
            $value = trim((string)($data[$field] ?? ''));
            if ($value === '' || mb_strlen($value) > 255) {
                return ['error' => 'Loại bằng cấp, cơ sở đào tạo và tên bằng cấp là bắt buộc, tối đa 255 ký tự.'];
            }
            $fields[$field] = $value;
        }
        if (mb_strlen($fields['qualification_type']) > 100) {
            return ['error' => 'Loại bằng cấp không được vượt quá 100 ký tự.'];
        }

        $year = filter_var($data['year'] ?? null, FILTER_VALIDATE_INT);
        if (!$year || $year < 1900 || $year > (int)date('Y')) {
            return ['error' => 'Năm cấp bằng không hợp lệ.'];
        }
        $fields['year'] = $year;

        return $fields;
    }

    private function reviewTransaction(
        Connection $connection,
        callable $callback
    ): mixed {
        // Khởi tạo audit trước khi bắt đầu transaction.
        // Nếu thất bại, callback chưa chạy và DB chưa bị thay đổi.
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

        // Không phân loại lỗi kiểm tra trạng thái thành BEGIN_FAILED:
        // trạng thái transaction chưa xác định thì phải giữ file upload.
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

        // Transaction có sẵn không thuộc quyền sở hữu của helper này.
        // Không rollback và không cho phép cleanup file upload.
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
                $active = $connection->inTransaction()
                    || $driver->inTransaction();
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
                'Doctor qualification resubmission rollback failed: cause=%s',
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
            'Doctor qualification resubmission transaction failed: outcome=%s cause=%s',
            $exception->outcome,
            $cause ? $cause::class : $exception::class
        ));
    }

    private function deleteUploadedCertificate(string $storageKey): void
    {
        try {
            (new PrivateFileStorageService())->delete($storageKey);
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Unable to remove unused qualification upload: cause=%s',
                $exception::class
            ));
        }
    }

    private function publicQualificationData($qualification): array
    {
        $reviews = [];

        foreach ($qualification->doctor_qualification_reviews ?? [] as $review) {
            $reviewedAt = $review->reviewed_at;

            $reviews[] = [
                'decision' => (string)$review->decision,
                'reason' => $review->reason !== null
                    ? (string)$review->reason
                    : null,
                'reviewed_at' => $reviewedAt instanceof \DateTimeInterface
                    ? $reviewedAt->format(DATE_ATOM)
                    : (string)$reviewedAt,
            ];
        }

        return [
            'id' => (int)$qualification->id,
            'qualification_type' => (string)$qualification->qualification_type,
            'institution' => (string)$qualification->institution,
            'title' => (string)$qualification->title,
            'year' => (int)$qualification->year,
            'has_certificate_file' => (bool)$qualification->certificate_file,
            'verified_status' => (string)$qualification->verified_status,
            'reviews' => $reviews,
        ];
    }
}
