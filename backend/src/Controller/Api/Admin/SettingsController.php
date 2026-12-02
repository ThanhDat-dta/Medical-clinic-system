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
use RuntimeException;
use Throwable;

/**
 * "Cài đặt hệ thống" - 3 phần: Cài đặt chung + Thông tin phòng khám (1 dòng
 * duy nhất trong clinic_settings), Phân quyền (đếm số user thật theo từng
 * role - chưa hỗ trợ tự tạo role mới, đó là việc lớn hơn ngoài phạm vi demo
 * này), Nhật ký hệ thống (đọc thật từ bảng audit_logs).
 */
class SettingsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $settings = $this->fetchTable('ClinicSettings')->find()->firstOrFail();

        return $this->respond(['settings' => $settings]);
    }

    public function update()
    {
        $table = $this->fetchTable('ClinicSettings');
        $settings = $table->find()->firstOrFail();
        $data = $this->request->getData();
        $allowedFields = [
            'opening_time', 'closing_time', 'max_patients_per_day',
            'default_slot_duration_minutes', 'allow_online_booking',
            'require_admin_approval', 'auto_email_confirmation',
            'clinic_name', 'clinic_address', 'clinic_phone', 'clinic_email',
            'late_arrival_first_threshold_minutes', 'late_arrival_second_threshold_minutes',
        ];
        $data = array_intersect_key($data, array_flip($allowedFields));
        if ($data === []) {
            return $this->respondError('Không có cài đặt hợp lệ để lưu.', 422);
        }

        foreach (['allow_online_booking', 'require_admin_approval', 'auto_email_confirmation'] as $field) {
            if (array_key_exists($field, $data) && !is_bool($data[$field])) {
                return $this->respondError('Giá trị cài đặt bật/tắt không hợp lệ.', 422);
            }
        }
        foreach ([
            'max_patients_per_day' => [1, 10000],
            'default_slot_duration_minutes' => [5, 120],
            'late_arrival_first_threshold_minutes' => [1, 240],
            'late_arrival_second_threshold_minutes' => [2, 480],
        ] as $field => [$minimum, $maximum]) {
            if (array_key_exists($field, $data)) {
                $value = filter_var($data[$field], FILTER_VALIDATE_INT);
                if ($value === false || $value < $minimum || $value > $maximum) {
                    return $this->respondError('Giá trị giới hạn bệnh nhân hoặc thời lượng khám không hợp lệ.', 422);
                }
                $data[$field] = $value;
            }
        }
        $lateThresholdsAreBeingUpdated =
            array_key_exists('late_arrival_first_threshold_minutes', $data)
            || array_key_exists('late_arrival_second_threshold_minutes', $data);

        if ($lateThresholdsAreBeingUpdated) {
            $firstLateThreshold = (int)(
                $data['late_arrival_first_threshold_minutes']
                ?? $settings->late_arrival_first_threshold_minutes
            );

            $secondLateThreshold = (int)(
                $data['late_arrival_second_threshold_minutes']
                ?? $settings->late_arrival_second_threshold_minutes
            );

            if ($secondLateThreshold <= $firstLateThreshold) {
                return $this->respondError(
                    'Ngưỡng đến muộn thứ hai phải lớn hơn ngưỡng thứ nhất.',
                    422
                );
            }
        }
        foreach (['opening_time', 'closing_time'] as $field) {
            if (array_key_exists($field, $data) &&
                (!is_string($data[$field]) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $data[$field]))) {
                return $this->respondError('Giờ mở cửa và đóng cửa không hợp lệ.', 422);
            }
        }
        $openingTime = $this->formatTime($data['opening_time'] ?? $settings->opening_time);
        $closingTime = $this->formatTime($data['closing_time'] ?? $settings->closing_time);
        if (substr($openingTime, 0, 5) >= substr($closingTime, 0, 5)) {
            return $this->respondError('Giờ đóng cửa phải sau giờ mở cửa trong cùng ngày.', 422);
        }
        if (isset($data['clinic_email']) && $data['clinic_email'] !== '' &&
            (!is_string($data['clinic_email']) || !filter_var($data['clinic_email'], FILTER_VALIDATE_EMAIL))) {
            return $this->respondError('Email phòng khám không hợp lệ.', 422);
        }

        $previousLateThresholds = [
            'first' => (int)$settings->late_arrival_first_threshold_minutes,
            'second' => (int)$settings->late_arrival_second_threshold_minutes,
        ];
        $settings = $table->patchEntity($settings, $data);
        $connection = $table->getConnection();

        $actorId = $this->currentUserId();

        try {
            $settings = $this->settingsTransaction(
                $connection,
                function (TransactionalAuditWriter $audit) use (
                    $connection,
                    $table,
                    $settings,
                    $actorId,
                    $previousLateThresholds
                ) {
                    $audit->assertActive($connection);

                    $savedSettings = $table->saveOrFail(
                        $settings,
                        ['atomic' => false]
                    );

                    $audit->log(
                        $connection,
                        $actorId,
                        'update_clinic_settings',
                        'ClinicSettings',
                        (int)$savedSettings->id,
                        [
                            'late_arrival_thresholds_before' => $previousLateThresholds,
                            'late_arrival_thresholds_after' => [
                                'first' => (int)$savedSettings->late_arrival_first_threshold_minutes,
                                'second' => (int)$savedSettings->late_arrival_second_threshold_minutes,
                            ],
                        ],
                        null
                    );

                    return $savedSettings;
                }
            );
        } catch (ClinicTransactionOutcomeException $exception) {
            Log::error(sprintf(
                'Clinic settings transaction failed: outcome=%s cause=%s',
                $exception->outcome,
                $exception->getPrevious()
                    ? $exception->getPrevious()::class
                    : $exception::class
            ));

            $this->respondTransactionOutcome($exception);
            return;
        }
        return $this->respond(['settings' => $settings, 'message' => 'Đã lưu cài đặt hệ thống.']);
    }

    private function settingsTransaction(
        Connection $connection,
        callable $callback
    ): mixed {
        $driver = $connection->getWriteDriver();

        if ($connection->inTransaction() || $driver->inTransaction()) {
            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                'TRANSACTION_ALREADY_ACTIVE'
            );
        }

        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);

        try {
            $connection->begin();

            if (!$connection->inTransaction() || !$driver->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            try {
                $connectionActive = $connection->inTransaction();
                $driverActive = $driver->inTransaction();
            } catch (Throwable) {
                $connectionActive = true;
                $driverActive = true;
            }

            if (!$connectionActive && !$driverActive) {
                throw new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    $failure
                );
            }

            $rolledBack = $this->rollbackSettings($connection);

            throw new ClinicTransactionOutcomeException(
                $rolledBack
                    ? ClinicTransactionOutcomeException::ROLLED_BACK
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $rolledBack
                    ? ClinicTransactionOutcomeException::BEGIN_FAILED
                    : ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure
            );
        }

        try {
            $audit->assertActive($connection);
            $result = $callback($audit);
            $audit->assertActive($connection);
        } catch (Throwable $failure) {
            $rolledBack = $this->rollbackSettings($connection);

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

    private function rollbackSettings(Connection $connection): bool
    {
        try {
            $driver = $connection->getWriteDriver();
            $rolledBack = $connection->rollback();

            return $rolledBack
                && !$driver->inTransaction()
                && !$connection->inTransaction();
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Clinic settings rollback failed: cause=%s',
                $exception::class
            ));

            return false;
        }
    }

    private function formatTime(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i:s');
        }

        return substr((string)$value, 0, 8);
    }

    /** "Phân quyền" - số lượng tài khoản thật theo từng vai trò trong hệ thống */
    public function permissions()
    {
        $usersTable = $this->fetchTable('Users');
        $counts = $usersTable->find()
            ->select(['role' => 'role', 'total' => $usersTable->find()->func()->count('*')])
            ->group('role')
            ->all()
            ->combine('role', 'total')
            ->toArray();

        $roles = [
            [
                'key' => 'admin',
                'label' => 'Quản trị viên',
                'description' => 'Toàn quyền quản lý hệ thống: bác sĩ, lịch hẹn, thuốc, bài viết, cài đặt.',
                'count' => (int)($counts['admin'] ?? 0),
            ],
            [
                'key' => 'receptionist',
                'label' => 'Lễ tân',
                'description' => 'Quản lý lịch hẹn, check-in bệnh nhân. Không có quyền cài đặt hệ thống.',
                'count' => (int)($counts['receptionist'] ?? 0),
            ],
            [
                'key' => 'doctor',
                'label' => 'Bác sĩ',
                'description' => 'Quản lý lịch làm việc, hồ sơ bệnh nhân đã khám, viết bài chuyên môn.',
                'count' => (int)($counts['doctor'] ?? 0),
            ],
            [
                'key' => 'patient',
                'label' => 'Bệnh nhân',
                'description' => 'Đặt lịch khám, xem hồ sơ sức khỏe cá nhân, trò chuyện với trợ lý AI.',
                'count' => (int)($counts['patient'] ?? 0),
            ],
        ];

        return $this->respond(['roles' => $roles]);
    }

    /** "Nhật ký hệ thống" - đọc thật từ bảng audit_logs */
    public function auditLogs()
    {
        $logs = $this->fetchTable('AuditLogs')->find()
            ->contain(['Users'])
            ->order(['AuditLogs.created_at' => 'DESC'])
            ->limit(100)
            ->all()
            ->toArray();

        return $this->respond(['logs' => $logs]);
    }
}