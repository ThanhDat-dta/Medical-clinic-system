<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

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
        ] as $field => [$minimum, $maximum]) {
            if (array_key_exists($field, $data)) {
                $value = filter_var($data[$field], FILTER_VALIDATE_INT);
                if ($value === false || $value < $minimum || $value > $maximum) {
                    return $this->respondError('Giá trị giới hạn bệnh nhân hoặc thời lượng khám không hợp lệ.', 422);
                }
                $data[$field] = $value;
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

        $settings = $table->patchEntity($settings, $data);
        $table->saveOrFail($settings);

        (new AuditLogger())->log($this->currentUserId(), 'update_clinic_settings', 'ClinicSettings', $settings->id);

        return $this->respond(['settings' => $settings, 'message' => 'Đã lưu cài đặt hệ thống.']);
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
            ->order(['created_at' => 'DESC'])
            ->limit(100)
            ->all()
            ->toArray();

        return $this->respond(['logs' => $logs]);
    }
}