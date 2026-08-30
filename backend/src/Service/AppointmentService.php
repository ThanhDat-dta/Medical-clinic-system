<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Validation\Validation;
use RuntimeException;

/**
 * AppointmentService
 *
 * Toàn bộ logic nghiệp vụ đặt/hủy/dời lịch khám nằm ở đây (tách khỏi Controller
 * để dễ test và tái sử dụng, ví dụ: từ Command line, Queue Job, hoặc API khác).
 *
 * Quy tắc hủy/dời lịch (theo yêu cầu nghiệp vụ):
 *  - Còn > 24h trước giờ khám: được hủy / dời lịch tự do
 *  - Còn 2h - 24h: được phép nhưng yêu cầu xác nhận rõ ràng (double-confirm ở FE)
 *  - Còn < 2h: không cho bệnh nhân tự hủy/dời
 *  - Đã quá giờ khám: không cho dời
 *  - Đã khám xong (status = completed): không cho thao tác
 *  - Bác sĩ có thể hủy bất kỳ lúc nào nhưng bắt buộc nhập lý do + chờ admin xác nhận
 */
class AppointmentService
{
    use LocatorAwareTrait;

    public const RULE_FREE_CANCEL_HOURS = 24;
    public const RULE_CONFIRM_REQUIRED_HOURS = 2;
    public const WAITLIST_TIMEOUT_MINUTES = 5;
    public const MAX_CAPACITY_PERCENT_DEFAULT = 90;

    /**
     * Slot duration mặc định theo loại khám (phút), dùng khi bác sĩ chưa cấu hình riêng.
     */
    public const DEFAULT_SLOT_DURATION = [
        'quick_followup' => 12,
        'regular' => 25,
        'first_visit' => 35,
        'deep_consultation' => 50,
        'emergency' => 20,
        'internal' => 20,
    ];

    /**
     * Kiểm tra một hành động (cancel|reschedule) có được phép thực hiện tại thời điểm
     * hiện tại hay không, dựa trên khoảng cách tới giờ khám và trạng thái lịch.
     *
     * @return array{allowed: bool, requiresConfirmation: bool, reason: string|null}
     */
    public function checkActionAllowed(array $appointment, string $action, string $actorRole): array
    {
        $status = $appointment['status'];

        if (in_array($status, ['completed'], true)) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Lịch khám đã hoàn thành, không thể thao tác.'];
        }

        if (in_array($status, ['cancelled', 'no_show'], true)) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Lịch khám đã bị hủy hoặc không đến khám trước đó.'];
        }

        $scheduledAt = new FrozenTime($appointment['scheduled_at']);
        $now = FrozenTime::now();
        $hoursUntil = $now->diffInMinutes($scheduledAt, false) / 60;

        // Bác sĩ: luôn được phép hủy (kèm lý do), sẽ chờ admin xác nhận ở Controller.
        if ($actorRole === 'doctor' && $action === 'cancel') {
            return ['allowed' => true, 'requiresConfirmation' => false, 'reason' => null];
        }

        // Admin luôn được thao tác.
        if ($actorRole === 'admin') {
            return ['allowed' => true, 'requiresConfirmation' => false, 'reason' => null];
        }

        // Bệnh nhân:
        if ($hoursUntil < 0) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Đã quá giờ khám, không thể tự thao tác.'];
        }

        if ($hoursUntil < self::RULE_CONFIRM_REQUIRED_HOURS) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Còn dưới 2 giờ trước giờ khám, vui lòng liên hệ trực tiếp phòng khám để được hỗ trợ.'];
        }

        if ($hoursUntil < self::RULE_FREE_CANCEL_HOURS) {
            return ['allowed' => true, 'requiresConfirmation' => true, 'reason' => 'Còn dưới 24 giờ, vui lòng xác nhận lại thao tác này.'];
        }

        return ['allowed' => true, 'requiresConfirmation' => false, 'reason' => null];
    }

    /**
     * Tìm các slot còn trống của bác sĩ trong 1 ngày, dựa vào doctor_schedules
     * và appointments đã đặt. Không cho đặt vượt quá max_capacity_percent.
     */
    public function findAvailableSlots(int $doctorId, FrozenTime $date): array
    {
        $schedulesTable = $this->getTableLocator()->get('DoctorSchedules');
        $appointmentsTable = $this->getTableLocator()->get('Appointments');

        $dayOfWeek = (int)$date->format('w');
        $schedules = $schedulesTable->find()
            ->where(['doctor_id' => $doctorId, 'day_of_week' => $dayOfWeek, 'is_active' => true])
            ->all();

        $slots = [];
        foreach ($schedules as $schedule) {
            $slotMinutes = $schedule->slot_duration_minutes;
            $maxPercent = $schedule->max_capacity_percent ?: self::MAX_CAPACITY_PERCENT_DEFAULT;

            $start = FrozenTime::parse($date->format('Y-m-d') . ' ' . $schedule->start_time);
            $end = FrozenTime::parse($date->format('Y-m-d') . ' ' . $schedule->end_time);

            $totalSlotCount = (int)floor($end->diffInMinutes($start) / $slotMinutes);
            $bookableSlotCount = (int)floor($totalSlotCount * ($maxPercent / 100));

            $cursor = $start->copy();
            $generated = 0;
            while ($cursor < $end && $generated < $bookableSlotCount) {
                $slotEnd = $cursor->copy()->addMinutes($slotMinutes);

                $isTaken = $appointmentsTable->find()
                    ->where([
                        'doctor_id' => $doctorId,
                        'scheduled_at' => $cursor->format('Y-m-d H:i:s'),
                        'status NOT IN' => ['cancelled', 'no_show'],
                    ])
                    ->count() > 0;

                if (!$isTaken && $cursor->isFuture()) {
                    $slots[] = [
                        'start' => $cursor->toIso8601String(),
                        'end' => $slotEnd->toIso8601String(),
                        'shift' => $schedule->shift,
                    ];
                }

                $cursor = $slotEnd;
                $generated++;
            }
        }

        return $slots;
    }

    /**
     * Đặt lịch khám mới. Nếu slot đã bị người khác giữ, ném RuntimeException để
     * Controller gợi ý slot trống khác hoặc bác sĩ cùng chuyên khoa (không tự
     * động đưa vào waitlist ở đây — waitlist xử lý riêng qua WaitlistService).
     */
    public function bookAppointment(array $data): array
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');

        $duration = self::DEFAULT_SLOT_DURATION[$data['appointment_type']] ?? 25;

        $conflict = $appointmentsTable->find()
            ->where([
                'doctor_id' => $data['doctor_id'],
                'scheduled_at' => $data['scheduled_at'],
                'status NOT IN' => ['cancelled', 'no_show'],
            ])
            ->count();

        if ($conflict > 0) {
            throw new RuntimeException('SLOT_TAKEN');
        }

        $entity = $appointmentsTable->newEntity([
            'patient_id' => $data['patient_id'],
            'doctor_id' => $data['doctor_id'],
            'specialty_id' => $data['specialty_id'] ?? null,
            'appointment_type' => $data['appointment_type'] ?? 'regular',
            'scheduled_at' => $data['scheduled_at'],
            'duration_minutes' => $duration,
            'status' => 'pending',
            'patient_note' => $data['patient_note'] ?? null,
        ]);

        if (!$appointmentsTable->save($entity)) {
            throw new RuntimeException('VALIDATION_FAILED');
        }

        return $entity->toArray();
    }

    public function cancelAppointment(int $appointmentId, string $actorRole, ?string $reason = null): void
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $appointment = $appointmentsTable->get($appointmentId);

        $check = $this->checkActionAllowed($appointment->toArray(), 'cancel', $actorRole);
        if (!$check['allowed']) {
            throw new RuntimeException($check['reason'] ?? 'ACTION_NOT_ALLOWED');
        }

        if ($actorRole === 'doctor' && empty($reason)) {
            throw new RuntimeException('Bác sĩ hủy lịch bắt buộc phải nhập lý do cụ thể.');
        }

        $appointment->status = $actorRole === 'doctor' ? 'pending' : 'cancelled'; // bác sĩ hủy -> chờ admin xác nhận
        $appointment->cancel_reason = $reason;
        $appointment->cancelled_by = $actorRole;
        $appointment->cancelled_at = FrozenTime::now();

        if ($actorRole === 'doctor') {
            $appointment->admin_note = '[Chờ admin xác nhận hủy do bác sĩ yêu cầu] ' . $reason;
        }

        $appointmentsTable->saveOrFail($appointment);
    }

    public function rescheduleAppointment(int $appointmentId, string $newScheduledAt, string $actorRole): array
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $appointment = $appointmentsTable->get($appointmentId);

        $check = $this->checkActionAllowed($appointment->toArray(), 'reschedule', $actorRole);
        if (!$check['allowed']) {
            throw new RuntimeException($check['reason'] ?? 'ACTION_NOT_ALLOWED');
        }

        $conflict = $appointmentsTable->find()
            ->where([
                'doctor_id' => $appointment->doctor_id,
                'scheduled_at' => $newScheduledAt,
                'status NOT IN' => ['cancelled', 'no_show'],
                'id !=' => $appointmentId,
            ])
            ->count();

        if ($conflict > 0) {
            throw new RuntimeException('SLOT_TAKEN');
        }

        $appointment->scheduled_at = $newScheduledAt;
        $appointment->status = 'pending'; // cần xác nhận lại
        $appointmentsTable->saveOrFail($appointment);

        return $appointment->toArray();
    }
}
