<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Database\Connection;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Validation\Validation;
use LogicException;
use RuntimeException;
use Throwable;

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
    public const SLOT_HOLD_MINUTES = 5;
    public const MAX_CAPACITY_PERCENT_DEFAULT = 90;

    /**
     * Slot duration mặc định theo loại khám (phút), dùng khi bác sĩ chưa cấu hình riêng.
     */
    public const DEFAULT_SLOT_DURATION = [
        'quick_followup' => 15,
        'regular' => 25,
        'first_visit' => 35,
        'deep_consultation' => 30,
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
        if ($actorRole === 'patient' && !in_array($status, ['pending', 'confirmed'], true)) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Chỉ có thể tự thao tác lịch chưa bắt đầu khám.'];
        }
        if (!empty($appointment['cancellation_requested_at'])) {
            return ['allowed' => false, 'requiresConfirmation' => false, 'reason' => 'Yêu cầu hủy lịch đang chờ quản trị viên xử lý.'];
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
     *
     * QUAN TRỌNG: chỉ tính các ca làm việc đã được admin DUYỆT (status =
     * 'approved'). Ca đang "pending" chờ duyệt hoặc đã "rejected" sẽ không
     * được tính vào khung giờ trống, tránh bệnh nhân đặt được lịch vào ca
     * chưa chính thức có hiệu lực.
     */
    public function findAvailableSlots(
        int $doctorId,
        FrozenTime $date,
        string $appointmentType = 'regular',
        ?int $ignoreAppointmentId = null,
        ?int $ignoreWaitlistId = null,
        ?int $ignoreHoldId = null,
        bool $internalBooking = false
    ): array
    {
        $duration = $this->appointmentDuration($appointmentType);
        $schedulesTable = $this->getTableLocator()->get('DoctorSchedules');
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $settings = $this->getClinicSettings();
        $clinicOpeningTime = $this->formatClinicTime($settings->opening_time);
        $clinicClosingTime = $this->formatClinicTime($settings->closing_time);
        if (!$settings->allow_online_booking && !$internalBooking) {
            return [];
        }

        $dayOfWeek = (int)$date->format('w');
        $schedules = $schedulesTable->find()
            ->where([
                'doctor_id' => $doctorId,
                'day_of_week' => $dayOfWeek,
                'is_active' => true,
                'status' => 'approved',
            ])
            ->all();

        $capacityStart = FrozenTime::parse($date->format('Y-m-d') . ' 00:00:00');
        $capacityEnd = $capacityStart->addDays(1);
        $capacityQuery = $appointmentsTable->find()
            ->where([
                'scheduled_at >=' => $capacityStart,
                'scheduled_at <' => $capacityEnd,
                'status NOT IN' => ['cancelled', 'no_show'],
            ]);
        if ($ignoreAppointmentId !== null) {
            $capacityQuery->where(['id !=' => $ignoreAppointmentId]);
        }
        if ($capacityQuery->count() >= (int)$settings->max_patients_per_day) {
            return [];
        }

        $slots = [];
        $dayStart = FrozenTime::parse($date->format('Y-m-d') . ' 00:00:00')->subHours(4);
        $dayEnd = FrozenTime::parse($date->format('Y-m-d') . ' 23:59:59');
        $existingQuery = $appointmentsTable->find()
            ->where([
                'doctor_id' => $doctorId,
                'scheduled_at >=' => $dayStart,
                'scheduled_at <=' => $dayEnd,
                'status NOT IN' => ['cancelled', 'no_show'],
            ]);
        if ($ignoreAppointmentId !== null) {
            $existingQuery->where(['id !=' => $ignoreAppointmentId]);
        }
        $existingAppointments = $existingQuery->all()->toArray();
        $scheduleExceptions = $this->getTableLocator()->get('DoctorScheduleExceptions')->find()
            ->where([
                'doctor_id' => $doctorId,
                'status' => 'approved',
                'starts_at <' => $dayEnd,
                'ends_at >' => $dayStart,
            ])
            ->all()
            ->toArray();
        $offeredSlotsQuery = $this->getTableLocator()->get('AppointmentWaitlist')->find()
            ->where([
                'doctor_id' => $doctorId,
                'desired_date' => $date->format('Y-m-d'),
                'status' => 'offered',
                'offer_expires_at >' => FrozenTime::now(),
            ]);
        if ($ignoreWaitlistId !== null) {
            $offeredSlotsQuery->where(['id !=' => $ignoreWaitlistId]);
        }
        $offeredTimestamps = [];
        foreach ($offeredSlotsQuery->all() as $offeredEntry) {
            if ($offeredEntry->offered_slot_at) {
                $offeredTimestamps[] = (new FrozenTime($offeredEntry->offered_slot_at))->getTimestamp();
            }
        }

        $activeHoldsQuery = $this->getTableLocator()->get('AppointmentSlotHolds')->find()
            ->where([
                'doctor_id' => $doctorId,
                'scheduled_at >=' => $dayStart,
                'scheduled_at <=' => $dayEnd,
                'expires_at >' => FrozenTime::now(),
            ]);
        if ($ignoreHoldId !== null) {
            $activeHoldsQuery->where(['id !=' => $ignoreHoldId]);
        }
        $activeHolds = $activeHoldsQuery->all()->toArray();

        foreach ($schedules as $schedule) {
            if (trim((string)$schedule->room) === '') {
                continue;
            }
            $slotMinutes = $schedule->slot_duration_minutes;
            $maxPercent = $schedule->max_capacity_percent ?: self::MAX_CAPACITY_PERCENT_DEFAULT;

            $start = FrozenTime::parse($date->format('Y-m-d') . ' ' . $schedule->start_time);
            $end = FrozenTime::parse($date->format('Y-m-d') . ' ' . $schedule->end_time);

            $totalSlotCount = (int)floor($end->diffInMinutes($start) / $slotMinutes);
            $bookableSlotCount = (int)floor($totalSlotCount * ($maxPercent / 100));

            $cursor = $start;
            $generated = 0;
            while ($cursor < $end && $generated < $bookableSlotCount) {
                $slotEnd = $cursor->addMinutes($slotMinutes);
                $appointmentEnd = $cursor->addMinutes($duration);
                $isTaken = false;

                if (in_array($cursor->getTimestamp(), $offeredTimestamps, true)) {
                    $isTaken = true;
                }
                if ($appointmentEnd <= $end
                    && $cursor->format('H:i:s') >= $clinicOpeningTime
                    && $appointmentEnd->format('H:i:s') <= $clinicClosingTime) {
                    foreach ($existingAppointments as $existingAppointment) {
                        $existingStart = new FrozenTime($existingAppointment->scheduled_at);
                        $existingEnd = $existingStart->addMinutes((int)$existingAppointment->duration_minutes);
                        if ($cursor < $existingEnd && $appointmentEnd > $existingStart) {
                            $isTaken = true;
                            break;
                        }
                    }
                    foreach ($activeHolds as $activeHold) {
                        $holdStart = new FrozenTime($activeHold->scheduled_at);
                        $holdEnd = $holdStart->addMinutes((int)$activeHold->duration_minutes);
                        if ($cursor < $holdEnd && $appointmentEnd > $holdStart) {
                            $isTaken = true;
                            break;
                        }
                    }
                    foreach ($scheduleExceptions as $exception) {
                        if ($cursor < new FrozenTime($exception->ends_at)
                            && $appointmentEnd > new FrozenTime($exception->starts_at)) {
                            $isTaken = true;
                            break;
                        }
                    }
                } else {
                    $isTaken = true;
                }

                if (!$isTaken && $cursor->isFuture()) {
                    $slots[] = [
                        'start' => $cursor->toIso8601String(),
                        'end' => $appointmentEnd->toIso8601String(),
                        'shift' => $schedule->shift,
                        'doctor_schedule_id' => (int)$schedule->id,
                        'room' => trim((string)$schedule->room),
                    ];
                }

                $cursor = $slotEnd;
                $generated++;
            }
        }

        usort($slots, static function (array $a, array $b): int {
            return strcmp($a['start'], $b['start']);
        });

        return $slots;
    }

    public function createSlotHold(array $data): array
    {
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $patientId = (int)($data['patient_id'] ?? 0);
        $appointmentType = (string)($data['appointment_type'] ?? 'quick_followup');
        $scheduledAtValue = (string)($data['scheduled_at'] ?? '');
        $duration = $this->appointmentDuration($appointmentType);
        if ($doctorId < 1 || $patientId < 1 || $scheduledAtValue === '') {
            throw new RuntimeException('INVALID_SCHEDULED_AT');
        }

        $scheduledAt = new FrozenTime($scheduledAtValue);
        if ($scheduledAt <= FrozenTime::now()) {
            throw new RuntimeException('APPOINTMENT_IN_PAST');
        }

        $holdsTable = $this->getTableLocator()->get('AppointmentSlotHolds');
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        if (!$this->getClinicSettings()->allow_online_booking) {
            throw new RuntimeException('ONLINE_BOOKING_DISABLED');
        }

        return $appointmentsTable->getConnection()->transactional(function () use (
            $holdsTable,
            $appointmentsTable,
            $doctorId,
            $patientId,
            $appointmentType,
            $scheduledAt,
            $duration
        ): array {
            $connection = $appointmentsTable->getConnection();
            $this->lockBookingResources($connection, $doctorId, $patientId);
            $holdsTable->deleteAll(['expires_at <=' => FrozenTime::now()]);
            $previousHold = $holdsTable->find()
                ->where(['patient_id' => $patientId, 'expires_at >' => FrozenTime::now()])
                ->order(['created_at' => 'DESC'])
                ->first();
            $slots = $this->findAvailableSlots(
                $doctorId,
                $scheduledAt,
                $appointmentType,
                null,
                null,
                $previousHold ? (int)$previousHold->id : null
            );
            foreach ($slots as $slot) {
                if ((new FrozenTime($slot['start']))->getTimestamp() === $scheduledAt->getTimestamp()) {
                    if ($this->patientHasOverlappingAppointment($patientId, $scheduledAt, $duration)) {
                        throw new RuntimeException('PATIENT_SLOT_TAKEN');
                    }
                    $hold = $holdsTable->newEntity([
                        'patient_id' => $patientId,
                        'doctor_id' => $doctorId,
                        'appointment_type' => $appointmentType,
                        'scheduled_at' => $scheduledAt,
                        'duration_minutes' => $duration,
                        'expires_at' => FrozenTime::now()->addMinutes(self::SLOT_HOLD_MINUTES),
                    ]);
                    $holdsTable->saveOrFail($hold);
                    $holdsTable->deleteAll([
                        'patient_id' => $patientId,
                        'id !=' => $hold->id,
                    ]);

                    return $hold->toArray();
                }
            }

            throw new RuntimeException('SLOT_TAKEN');
        });
    }

    public function releaseSlotHold(int $holdId, int $patientId): void
    {
        $holdsTable = $this->getTableLocator()->get('AppointmentSlotHolds');
        $hold = $holdsTable->find()
            ->where(['id' => $holdId, 'patient_id' => $patientId])
            ->first();
        if ($hold) {
            $holdsTable->deleteOrFail($hold);
        }
    }

    /**
     * Đặt lịch khám mới. Nếu slot đã bị người khác giữ, ném RuntimeException để
     * Controller gợi ý slot trống khác hoặc bác sĩ cùng chuyên khoa (không tự
     * động đưa vào waitlist ở đây — waitlist xử lý riêng qua WaitlistService).
     */
    public function bookAppointment(
        array $data,
        ?string $idempotencyKey = null,
        ?int $userId = null
    ): array
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $patientId = (int)($data['patient_id'] ?? 0);
        $appointmentType = (string)($data['appointment_type'] ?? 'regular');
        $duration = $this->appointmentDuration($appointmentType);
        $scheduledAtValue = (string)($data['scheduled_at'] ?? '');
        if ($doctorId < 1 || $patientId < 1 || $scheduledAtValue === '') {
            throw new RuntimeException('INVALID_SCHEDULED_AT');
        }
        $scheduledAt = new FrozenTime($scheduledAtValue);
        if ($scheduledAt <= FrozenTime::now()) {
            throw new RuntimeException('APPOINTMENT_IN_PAST');
        }
        if ($idempotencyKey !== null
            && ($userId === null || !preg_match('/^[\x21-\x7E]{1,128}$/D', $idempotencyKey))) {
            throw new RuntimeException('INVALID_IDEMPOTENCY_KEY');
        }

        return $appointmentsTable->getConnection()->transactional(function () use (
            $appointmentsTable,
            $data,
            $idempotencyKey,
            $userId,
            $doctorId,
            $patientId,
            $appointmentType,
            $duration,
            $scheduledAt
        ): array {
            $connection = $appointmentsTable->getConnection();
            $settings = $this->getClinicSettings();
            if (!$settings->allow_online_booking) {
                throw new RuntimeException('ONLINE_BOOKING_DISABLED');
            }
            $appointmentEnd = $scheduledAt->addMinutes($duration);
            if ($appointmentEnd->format('Y-m-d') !== $scheduledAt->format('Y-m-d')
                || $scheduledAt->format('H:i:s') < $this->formatClinicTime($settings->opening_time)
                || $appointmentEnd->format('H:i:s') > $this->formatClinicTime($settings->closing_time)) {
                throw new RuntimeException('OUTSIDE_CLINIC_HOURS');
            }
            $connection->execute(
                'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                ['date_key' => (int)$scheduledAt->format('Ymd')]
            );
            $this->lockBookingResources($appointmentsTable->getConnection(), $doctorId, $patientId);

            $idempotency = $idempotencyKey === null
                ? null
                : $this->claimAppointmentIdempotency(
                    $connection,
                    (int)$userId,
                    $idempotencyKey,
                    $data
                );
            if ($idempotency !== null) {
                return $idempotency;
            }

            $holdId = isset($data['hold_id']) ? (int)$data['hold_id'] : null;
            if ($holdId !== null) {
                $hold = $this->getTableLocator()->get('AppointmentSlotHolds')->find()
                    ->where([
                        'id' => $holdId,
                        'patient_id' => $patientId,
                        'doctor_id' => $doctorId,
                        'appointment_type' => $appointmentType,
                        'scheduled_at' => $scheduledAt,
                        'expires_at >' => FrozenTime::now(),
                    ])
                    ->first();
                if (!$hold) {
                    throw new RuntimeException('SLOT_HOLD_EXPIRED');
                }
            }

            $dayStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' 00:00:00');
            $dayEnd = $dayStart->addDays(1);
            $dailyAppointments = $appointmentsTable->find()
                ->where([
                    'scheduled_at >=' => $dayStart,
                    'scheduled_at <' => $dayEnd,
                    'status NOT IN' => ['cancelled', 'no_show'],
                ])
                ->count();
            if ($dailyAppointments >= (int)$settings->max_patients_per_day) {
                throw new RuntimeException('DAILY_CAPACITY_REACHED');
            }

            $availableSlots = $this->findAvailableSlots(
                $doctorId,
                $scheduledAt,
                $appointmentType,
                null,
                isset($data['waitlist_id']) ? (int)$data['waitlist_id'] : null,
                $holdId
            );
            $requestedTimestamp = $scheduledAt->getTimestamp();
            $selectedSlot = null;
            foreach ($availableSlots as $slot) {
                if ((new FrozenTime($slot['start']))->getTimestamp() === $requestedTimestamp) {
                    $selectedSlot = $slot;
                    break;
                }
            }
            if ($selectedSlot === null) {
                throw new RuntimeException('SLOT_TAKEN');
            }
            if ($this->patientHasOverlappingAppointment($patientId, $scheduledAt, $duration)) {
                throw new RuntimeException('PATIENT_SLOT_TAKEN');
            }

            $entity = $appointmentsTable->newEntity([
                'patient_id' => $data['patient_id'],
                'doctor_id' => $doctorId,
                'specialty_id' => $data['specialty_id'] ?? null,
                'appointment_type' => $appointmentType,
                'booking_source' => 'online',
                'scheduled_at' => $scheduledAt,
                'duration_minutes' => $duration,
                'doctor_schedule_id' => (int)$selectedSlot['doctor_schedule_id'],
                'room_snapshot' => (string)$selectedSlot['room'],
                'status' => $settings->require_admin_approval ? 'pending' : 'confirmed',
                'patient_note' => $data['patient_note'] ?? null,
            ]);

            if (!$appointmentsTable->save($entity)) {
                throw new RuntimeException('VALIDATION_FAILED');
            }
            $this->syncPatientProfileFromBookingForm($patientId, $data);
            if ($entity->status === 'confirmed' && $settings->auto_email_confirmation) {
                (new AppointmentNotificationService())->queueConfirmation((int)$entity->id);
            }
            (new QueueService())->enqueue(
                'appointment_booking_notifications',
                ['appointment_id' => (int)$entity->id],
                [
                    'queue' => 'default',
                    'priority' => 180,
                    'max_attempts' => 5,
                    'dedupe_key' => 'appointment-booking-notifications:' . (int)$entity->id,
                ]
            );
            if ($idempotencyKey !== null) {
                $connection->execute(
                    'UPDATE appointment_idempotency_keys
                     SET appointment_id = :appointment_id
                     WHERE user_id = :user_id
                       AND operation = :operation
                       AND idempotency_key = :idempotency_key',
                    [
                        'appointment_id' => (int)$entity->id,
                        'user_id' => (int)$userId,
                        'operation' => 'create_appointment',
                        'idempotency_key' => $idempotencyKey,
                    ]
                );
            }
            if ($holdId !== null) {
                $this->getTableLocator()->get('AppointmentSlotHolds')->deleteOrFail($hold);
            }

            return $entity->toArray();
        });
    }

    private function claimAppointmentIdempotency(
        $connection,
        int $userId,
        string $idempotencyKey,
        array $data
    ): ?array {
        $requestHash = hash('sha256', json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));
        $connection->execute(
            'DELETE FROM appointment_idempotency_keys
             WHERE user_id = :user_id
               AND operation = :operation
               AND idempotency_key = :idempotency_key
               AND expires_at <= NOW()',
            [
                'user_id' => $userId,
                'operation' => 'create_appointment',
                'idempotency_key' => $idempotencyKey,
            ]
        );
        $connection->execute(
            'INSERT INTO appointment_idempotency_keys
                (user_id, operation, idempotency_key, request_hash, expires_at)
             VALUES
                (:user_id, :operation, :idempotency_key, :request_hash, NOW() + INTERVAL \'24 hours\')
             ON CONFLICT (user_id, operation, idempotency_key) DO NOTHING',
            [
                'user_id' => $userId,
                'operation' => 'create_appointment',
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
            ]
        );
        $row = $connection->execute(
            'SELECT request_hash, appointment_id
             FROM appointment_idempotency_keys
             WHERE user_id = :user_id
               AND operation = :operation
               AND idempotency_key = :idempotency_key
             FOR UPDATE',
            [
                'user_id' => $userId,
                'operation' => 'create_appointment',
                'idempotency_key' => $idempotencyKey,
            ]
        )->fetch('assoc');

        if (!$row || !hash_equals((string)$row['request_hash'], $requestHash)) {
            throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
        }
        if ($row['appointment_id'] === null) {
            return null;
        }

        $appointment = $this->getTableLocator()
            ->get('Appointments')
            ->get((int)$row['appointment_id'])
            ->toArray();
        $appointment['_idempotent_replay'] = true;

        return $appointment;
    }

    public function createWalkIn(array $data): array
    {
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $patientId = (int)($data['patient_id'] ?? 0);
        $appointmentType = (string)($data['appointment_type'] ?? 'quick_followup');
        $duration = $this->appointmentDuration($appointmentType);
        if ($doctorId < 1 || $patientId < 1) {
            throw new RuntimeException('INVALID_WALK_IN');
        }

        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $schedulesTable = $this->getTableLocator()->get('DoctorSchedules');
        $now = FrozenTime::now();
        $today = $now->format('Y-m-d');
        $settings = $this->getClinicSettings();
        if ($now->format('H:i:s') >= $this->formatClinicTime($settings->closing_time)) {
            throw new RuntimeException('OUTSIDE_CLINIC_HOURS');
        }

        return $appointmentsTable->getConnection()->transactional(function () use (
            $appointmentsTable,
            $schedulesTable,
            $doctorId,
            $patientId,
            $appointmentType,
            $duration,
            $now,
            $today,
            $settings
        ): array {
            $connection = $appointmentsTable->getConnection();
            $connection->execute(
                'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                ['date_key' => (int)$now->format('Ymd')]
            );
            $this->lockBookingResources($connection, $doctorId, $patientId);

            $dailyCount = $appointmentsTable->find()
                ->where([
                    'scheduled_at >=' => FrozenTime::parse($today . ' 00:00:00'),
                    'scheduled_at <' => FrozenTime::parse($today . ' 00:00:00')->addDays(1),
                    'status NOT IN' => ['cancelled', 'no_show'],
                ])
                ->count();
            if ($dailyCount >= (int)$settings->max_patients_per_day) {
                throw new RuntimeException('DAILY_CAPACITY_REACHED');
            }

            $activeAppointments = $appointmentsTable->find()
                ->where([
                    'doctor_id' => $doctorId,
                    'scheduled_at >=' => FrozenTime::parse($today . ' 00:00:00')->subHours(4),
                    'scheduled_at <' => FrozenTime::parse($today . ' 00:00:00')->addDays(1),
                    'status NOT IN' => ['cancelled', 'no_show'],
                ])
                ->all()
                ->toArray();
            $activeHolds = $this->getTableLocator()->get('AppointmentSlotHolds')->find()
                ->where([
                    'doctor_id' => $doctorId,
                    'scheduled_at >=' => FrozenTime::parse($today . ' 00:00:00')->subHours(4),
                    'scheduled_at <' => FrozenTime::parse($today . ' 00:00:00')->addDays(1),
                    'expires_at >' => FrozenTime::now(),
                ])
                ->all()
                ->toArray();
            $schedules = $schedulesTable->find()
                ->where([
                    'doctor_id' => $doctorId,
                    'day_of_week' => (int)$now->format('w'),
                    'is_active' => true,
                    'status' => 'approved',
                ])
                ->all();

            $candidate = null;
            foreach ($schedules as $schedule) {
                $shiftStart = FrozenTime::parse($today . ' ' . $schedule->start_time);
                $shiftEnd = FrozenTime::parse($today . ' ' . $schedule->end_time);
                $minutesAfterShiftStart = max(0, (int)ceil(($now->getTimestamp() - $shiftStart->getTimestamp()) / 60));
                $quarterHourOffset = (int)ceil($minutesAfterShiftStart / 15) * 15;
                $cursor = $shiftStart->addMinutes($quarterHourOffset);
                while ($cursor->addMinutes($duration) <= $shiftEnd) {
                    $end = $cursor->addMinutes($duration);
                    $overlaps = false;
                    foreach ($activeAppointments as $appointment) {
                        $existingStart = new FrozenTime($appointment->scheduled_at);
                        $existingEnd = $existingStart->addMinutes((int)$appointment->duration_minutes);
                        if ($cursor < $existingEnd && $end > $existingStart) {
                            $overlaps = true;
                            break;
                        }
                    }
                    if (!$overlaps) {
                        foreach ($activeHolds as $hold) {
                            $holdStart = new FrozenTime($hold->scheduled_at);
                            if ($cursor < $holdStart->addMinutes((int)$hold->duration_minutes) && $end > $holdStart) {
                                $overlaps = true;
                                break;
                            }
                        }
                    }
                    if (!$overlaps) {
                        $clinicOpening = $this->formatClinicTime($settings->opening_time);
                        $clinicClosing = $this->formatClinicTime($settings->closing_time);
                        if ($cursor->format('H:i:s') >= $clinicOpening
                            && $end->format('H:i:s') <= $clinicClosing) {
                            $candidate = $cursor;
                            break 2;
                        }
                    }
                    $cursor = $cursor->addMinutes(15);
                }
            }
            if (!$candidate) {
                throw new RuntimeException('NO_WALK_IN_GAP');
            }
            if ($this->patientHasOverlappingAppointment($patientId, $candidate, $duration)) {
                throw new RuntimeException('PATIENT_SLOT_TAKEN');
            }

            $maxQueueNumber = $appointmentsTable->find()
                ->select(['max_number' => $appointmentsTable->find()->func()->max('queue_number')])
                ->where([
                    'doctor_id' => $doctorId,
                    'scheduled_at >=' => FrozenTime::parse($today . ' 00:00:00')->subHours(4),
                    'scheduled_at <' => FrozenTime::parse($today . ' 00:00:00')->addDays(1),
                ])
                ->first();
            $appointment = $appointmentsTable->newEntity([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'specialty_id' => $data['specialty_id'] ?? null,
                'appointment_type' => $appointmentType,
                'booking_source' => 'walk_in',
                'scheduled_at' => $candidate,
                'duration_minutes' => $duration,
                'queue_number' => ((int)($maxQueueNumber->max_number ?? 0)) + 1,
                'status' => 'checked_in',
                'checked_in_at' => FrozenTime::now(),
                'patient_note' => $data['patient_note'] ?? null,
            ]);
            $appointmentsTable->saveOrFail($appointment);

            return $appointment->toArray();
        });
    }

    private function appointmentDuration(string $appointmentType): int
    {
        if (!isset(self::DEFAULT_SLOT_DURATION[$appointmentType])) {
            throw new RuntimeException('INVALID_APPOINTMENT_TYPE');
        }

        if ($appointmentType === 'regular') {
            $settings = $this->getClinicSettings();
            return (int)$settings->default_slot_duration_minutes;
        }

        return self::DEFAULT_SLOT_DURATION[$appointmentType];
    }

    private function lockBookingResources($connection, int $doctorId, int $patientId): void
    {
        $connection->execute(
            'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
            ['doctor_id' => $doctorId]
        );
        $connection->execute(
            'SELECT pg_advisory_xact_lock(2, CAST(:patient_id AS INTEGER))',
            ['patient_id' => $patientId]
        );
    }

    private function patientHasOverlappingAppointment(
        int $patientId,
        FrozenTime $scheduledAt,
        int $duration,
        ?int $ignoreAppointmentId = null
    ): bool {
        $start = $scheduledAt;
        $end = $start->addMinutes($duration);
        $configuredDuration = (int)$this->getClinicSettings()->default_slot_duration_minutes;
        $lookbackMinutes = max(max(self::DEFAULT_SLOT_DURATION), $configuredDuration);
        $query = $this->getTableLocator()->get('Appointments')->find()
            ->where([
                'patient_id' => $patientId,
                'scheduled_at >=' => $start->subMinutes($lookbackMinutes),
                'scheduled_at <' => $end,
                'status NOT IN' => ['cancelled', 'no_show'],
            ]);
        if ($ignoreAppointmentId !== null) {
            $query->where(['id !=' => $ignoreAppointmentId]);
        }

        foreach ($query->all() as $existingAppointment) {
            $existingStart = new FrozenTime($existingAppointment->scheduled_at);
            $existingEnd = $existingStart->addMinutes((int)$existingAppointment->duration_minutes);
            if ($start < $existingEnd && $end > $existingStart) {
                return true;
            }
        }

        return false;
    }

    public function cancelAppointment(
        int $appointmentId,
        string $actorRole,
        ?string $reason = null,
        ?int $actorUserId = null
    ): void
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $connection = $appointmentsTable->getConnection();
        $this->assertAppointmentTransactionAvailable($connection);
        $auditFailure = null;
        $this->appointmentTransaction($connection, function () use (
            $connection,
            &$auditFailure,
            $appointmentsTable,
            $appointmentId,
            $actorRole,
            $reason,
            $actorUserId
        ): void {
            $connection->execute(
                'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                ['id' => $appointmentId]
            );
            $appointment = $appointmentsTable->get($appointmentId);
            $previousStatus = (string)$appointment->status;
            $previousScheduledAt = $appointment->scheduled_at->toIso8601String();
            $this->lockBookingResources(
                $connection,
                (int)$appointment->doctor_id,
                (int)$appointment->patient_id
            );
            $check = $this->checkActionAllowed($appointment->toArray(), 'cancel', $actorRole);
            if (!$check['allowed']) {
                throw new RuntimeException($check['reason'] ?? 'ACTION_NOT_ALLOWED');
            }
            if ($actorRole === 'doctor' && empty($reason)) {
                throw new RuntimeException('Bác sĩ hủy lịch bắt buộc phải nhập lý do cụ thể.');
            }

            $appointment->cancel_reason = $reason;
            $appointment->cancelled_by = $actorRole;
            if ($actorRole === 'doctor') {
                $appointment->cancellation_requested_at = FrozenTime::now();
                $appointment->cancelled_at = null;
                $appointment->admin_note = '[Chờ admin xác nhận hủy do bác sĩ yêu cầu] ' . $reason;
            } else {
                $appointment->status = 'cancelled';
                $appointment->cancelled_at = FrozenTime::now();
            }

            $appointmentsTable->saveOrFail($appointment, ['atomic' => false]);
            if ($actorRole !== 'doctor') {
                $notifications = new AppointmentNotificationService();
                $version = $notifications->incrementNotificationVersion($appointmentId);
                $notifications->supersedePendingAppointmentEmails(
                    $appointmentId,
                    $version
                );
                $notifications->queueCancellation($appointmentId);
            }
            if ($actorUserId !== null) {
                $this->writeAppointmentAudit(
                    $connection,
                    $auditFailure,
                    $actorUserId,
                    $actorRole === 'doctor' ? 'request_appointment_cancellation' : 'cancel_appointment',
                    $appointmentId,
                    [
                        'actor_role' => $actorRole,
                        'previous_status' => $previousStatus,
                        'status' => (string)$appointment->status,
                        'scheduled_at' => $previousScheduledAt,
                        'reason' => $reason,
                    ]
                );
            }
        }, $auditFailure);
    }


    /**
     * T?m gi? tr?ng c?a b?c s? ??ch trong m?t ng?y.
     * Nh?n vi?n c? th? h? tr? ??t n?i b? khi online booking ?ang t?t.
     */
    public function getDoctorTransferSlots(
        int $appointmentId,
        int $newDoctorId,
        string $date,
        string $actorRole
    ): array {
        if ($newDoctorId < 1) {
            throw new RuntimeException('INVALID_DOCTOR');
        }
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $date) {
            throw new RuntimeException('INVALID_DATE');
        }

        $appointments = $this->getTableLocator()->get('Appointments');
        $appointment = $appointments->get($appointmentId);
        $this->assertDoctorTransferEligible($appointment, $actorRole);

        $doctors = $this->getTableLocator()->get('Doctors');
        $doctor = $doctors->find()
            ->where(['id' => $newDoctorId, 'employment_status' => 'active'])
            ->first();
        if ($doctor === null) {
            throw new RuntimeException('DOCTOR_NOT_AVAILABLE');
        }

        $settings = $this->getClinicSettings();
        if ($actorRole === 'patient' && !$settings->allow_online_booking) {
            throw new RuntimeException('ONLINE_BOOKING_DISABLED');
        }

        $dateValue = new FrozenTime($date . ' 00:00:00');
        return $this->findAvailableSlots(
            $newDoctorId,
            $dateValue,
            (string)$appointment->appointment_type,
            $appointmentId,
            null,
            null,
            $actorRole !== 'patient'
        );
    }

    /**
     * Chuy?n l?ch sang b?c s? kh?c. Vi?c ??i b?c s?, ca l?m, gi? v? ph?ng
     * c?ng audit log ???c th?c hi?n trong m?t transaction.
     */
    public function transferAppointmentDoctor(
        int $appointmentId,
        int $newDoctorId,
        ?string $requestedScheduledAt,
        ?string $requestedDate,
        string $actorRole,
        ?int $actorUserId
    ): array {
        if ($newDoctorId < 1) {
            throw new RuntimeException('INVALID_DOCTOR');
        }
        if ($actorUserId === null || $actorUserId < 1) {
            throw new RuntimeException('ACTOR_REQUIRED');
        }

        $appointments = $this->getTableLocator()->get('Appointments');

        $targetTime = null;
        if ($requestedScheduledAt !== null && trim($requestedScheduledAt) !== '') {
            try {
                $targetTime = new FrozenTime($requestedScheduledAt);
            } catch (\Throwable $e) {
                throw new RuntimeException('INVALID_SCHEDULED_AT');
            }
            $date = $targetTime->format('Y-m-d');
            if ($requestedDate !== null && $requestedDate !== '' && $requestedDate !== $date) {
                throw new RuntimeException('DATE_TIME_MISMATCH');
            }
        } else {
            $date = ($requestedDate !== null && $requestedDate !== '')
                ? $requestedDate
                : FrozenTime::now()->format('Y-m-d');
        }

        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $date) {
            throw new RuntimeException('INVALID_DATE');
        }

        $dayStart = new FrozenTime($date . ' 00:00:00');
        if ($dayStart->format('Y-m-d') < FrozenTime::now()->format('Y-m-d')) {
            throw new RuntimeException('DATE_IN_PAST');
        }

        return $appointments->getConnection()->transactional(function () use (
            $appointments,
            $appointmentId,
            $newDoctorId,
            $targetTime,
            $date,
            $actorRole,
            $actorUserId
        ): array {
            $connection = $appointments->getConnection();

            DoctorEmploymentLock::acquire($connection, $newDoctorId);
            $connection->execute(
                'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                ['id' => $appointmentId]
            );
            $appointment = $appointments->get($appointmentId);
            $this->assertDoctorTransferEligible($appointment, $actorRole);

            $oldDoctorId = (int)$appointment->doctor_id;
            $patientId = (int)$appointment->patient_id;
            if ($oldDoctorId === $newDoctorId) {
                throw new RuntimeException('SAME_DOCTOR');
            }

            $settings = $this->getClinicSettings();
            $internalBooking = $actorRole !== 'patient';
            if (!$internalBooking && !$settings->allow_online_booking) {
                throw new RuntimeException('ONLINE_BOOKING_DISABLED');
            }

            $doctors = $this->getTableLocator()->get('Doctors');
            if ($doctors->getConnection() !== $connection) {
                throw new LogicException('DOCTOR_CONNECTION_MISMATCH');
            }
            $newDoctor = $doctors->find()
                ->where(['id' => $newDoctorId, 'employment_status' => 'active'])
                ->first();
            if ($newDoctor === null) {
                throw new RuntimeException('DOCTOR_NOT_AVAILABLE');
            }

            // Lock clinic date, then doctor IDs in a stable order, then patient.
            $connection->execute(
                'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                ['date_key' => (int)str_replace('-', '', $date)]
            );

            $doctorIds = array_values(array_unique([$oldDoctorId, $newDoctorId]));
            sort($doctorIds, SORT_NUMERIC);
            foreach ($doctorIds as $doctorId) {
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                    ['doctor_id' => $doctorId]
                );
            }
            $connection->execute(
                'SELECT pg_advisory_xact_lock(2, CAST(:patient_id AS INTEGER))',
                ['patient_id' => $patientId]
            );

            $availableSlots = $this->findAvailableSlots(
                $newDoctorId,
                new FrozenTime($date . ' 00:00:00'),
                (string)$appointment->appointment_type,
                $appointmentId,
                null,
                null,
                $internalBooking
            );

            if ($availableSlots === []) {
                throw new RuntimeException(
                    $date === FrozenTime::now()->format('Y-m-d')
                        ? 'NO_SLOTS_TODAY'
                        : 'NO_SLOTS_ON_SELECTED_DATE'
                );
            }

            $selectedSlot = null;
            if ($targetTime !== null) {
                $requestedTimestamp = $targetTime->getTimestamp();
                foreach ($availableSlots as $slot) {
                    if ((new FrozenTime($slot['start']))->getTimestamp() === $requestedTimestamp) {
                        $selectedSlot = $slot;
                        break;
                    }
                }
                if ($selectedSlot === null) {
                    throw new RuntimeException('SLOT_TAKEN');
                }
            } else {
                // Slots have been sorted chronologically; choose the nearest one.
                $selectedSlot = $availableSlots[0];
                $targetTime = new FrozenTime($selectedSlot['start']);
            }

            $duration = $this->appointmentDuration((string)$appointment->appointment_type);
            if ($this->patientHasOverlappingAppointment(
                $patientId,
                $targetTime,
                $duration,
                $appointmentId
            )) {
                throw new RuntimeException('PATIENT_SLOT_TAKEN');
            }

            $dayEnd = $dayStart = new FrozenTime($date . ' 00:00:00');
            $dayEnd = $dayEnd->addDays(1);
            $appointmentsOnDay = $appointments->find()
                ->where([
                    'scheduled_at >=' => $dayStart,
                    'scheduled_at <' => $dayEnd,
                    'status NOT IN' => ['cancelled', 'no_show'],
                    'id !=' => $appointmentId,
                ])
                ->count();
            if ($appointmentsOnDay >= (int)$settings->max_patients_per_day) {
                throw new RuntimeException('DAILY_CAPACITY_REACHED');
            }

            $oldScheduleId = (int)$appointment->doctor_schedule_id;
            $oldScheduledAt = $appointment->scheduled_at->toIso8601String();
            $oldRoom = (string)($appointment->room_snapshot ?? '');
            $oldStatus = (string)$appointment->status;

            $appointment->doctor_id = $newDoctorId;
            $appointment->doctor_schedule_id = (int)$selectedSlot['doctor_schedule_id'];
            $appointment->scheduled_at = $targetTime;
            $appointment->room_snapshot = (string)$selectedSlot['room'];
            $appointment->status = 'confirmed';
            $appointments->saveOrFail($appointment, ['atomic' => false]);

            $audit = (new AuditLogger())->forTransaction($connection);
            $audit->log(
                $connection,
                $actorUserId,
                'transfer_appointment_doctor',
                'Appointment',
                $appointmentId,
                [
                    'actor_role' => $actorRole,
                    'previous_doctor_id' => $oldDoctorId,
                    'doctor_id' => $newDoctorId,
                    'previous_doctor_schedule_id' => $oldScheduleId,
                    'doctor_schedule_id' => (int)$selectedSlot['doctor_schedule_id'],
                    'previous_scheduled_at' => $oldScheduledAt,
                    'scheduled_at' => $targetTime->toIso8601String(),
                    'previous_room' => $oldRoom,
                    'room' => (string)$selectedSlot['room'],
                    'previous_status' => $oldStatus,
                    'status' => 'confirmed',
                ],
                null
            );

            return $appointment->toArray();
        });
    }

    private function assertDoctorTransferEligible(
        \Cake\ORM\Entity $appointment,
        string $actorRole
    ): void {
        if ($actorRole === 'patient' && !in_array(
            (string)$appointment->status,
            ['pending', 'confirmed', 'late'],
            true
        )) {
            throw new RuntimeException('APPOINTMENT_NOT_TRANSFERABLE');
        }
        if (!in_array(
            (string)$appointment->status,
            ['pending', 'confirmed', 'late'],
            true
        )) {
            throw new RuntimeException('APPOINTMENT_NOT_TRANSFERABLE');
        }
        if ($appointment->cancellation_requested_at !== null) {
            throw new RuntimeException('CANCELLATION_REQUESTED');
        }
    }

    public function rescheduleAppointment(
        int $appointmentId,
        string $newScheduledAt,
        string $actorRole,
        ?int $actorUserId = null
    ): array
    {
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $appointment = $appointmentsTable->get($appointmentId);

        $check = $this->checkActionAllowed($appointment->toArray(), 'reschedule', $actorRole);
        if (!$check['allowed']) {
            throw new RuntimeException($check['reason'] ?? 'ACTION_NOT_ALLOWED');
        }

        $scheduledAt = new FrozenTime($newScheduledAt);
        if ($scheduledAt <= FrozenTime::now()) {
            throw new RuntimeException('APPOINTMENT_IN_PAST');
        }
        $connection = $appointmentsTable->getConnection();
        $this->assertAppointmentTransactionAvailable($connection);
        $auditFailure = null;
        return $this->appointmentTransaction($connection, function () use (
            $connection,
            &$auditFailure,
            $appointmentsTable,
            $appointmentId,
            $scheduledAt,
            $actorRole,
            $actorUserId
        ): array {
            $connection->execute(
                'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                ['id' => $appointmentId]
            );
            $appointment = $appointmentsTable->get($appointmentId);
            $previousScheduledAt = $appointment->scheduled_at->toIso8601String();
            $previousStatus = (string)$appointment->status;
            $check = $this->checkActionAllowed($appointment->toArray(), 'reschedule', $actorRole);
            if (!$check['allowed']) {
                throw new RuntimeException($check['reason'] ?? 'ACTION_NOT_ALLOWED');
            }
            $settings = $this->getClinicSettings();
            if ($actorRole === 'patient' && !$settings->allow_online_booking) {
                throw new RuntimeException('ONLINE_BOOKING_DISABLED');
            }
            $appointmentType = (string)$appointment->appointment_type;
            $duration = $this->appointmentDuration($appointmentType);
            $appointmentEnd = $scheduledAt->addMinutes($duration);
            if ($scheduledAt->format('H:i:s') < $this->formatClinicTime($settings->opening_time)
                || $appointmentEnd->format('Y-m-d') !== $scheduledAt->format('Y-m-d')
                || $appointmentEnd->format('H:i:s') > $this->formatClinicTime($settings->closing_time)) {
                throw new RuntimeException('OUTSIDE_CLINIC_HOURS');
            }

            $connection->execute(
                'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                ['date_key' => (int)$scheduledAt->format('Ymd')]
            );
            $this->lockBookingResources(
                $connection,
                (int)$appointment->doctor_id,
                (int)$appointment->patient_id
            );

            $availableSlots = $this->findAvailableSlots(
                (int)$appointment->doctor_id,
                $scheduledAt,
                $appointmentType,
                $appointmentId,
                null,
                null,
                $actorRole !== 'patient'
            );
            $requestedTimestamp = $scheduledAt->getTimestamp();
            $selectedSlot = null;
            foreach ($availableSlots as $slot) {
                if ((new FrozenTime($slot['start']))->getTimestamp() === $requestedTimestamp) {
                    $selectedSlot = $slot;
                    break;
                }
            }
            if ($selectedSlot === null) {
                throw new RuntimeException('SLOT_TAKEN');
            }
            if ($this->patientHasOverlappingAppointment(
                (int)$appointment->patient_id,
                $scheduledAt,
                $this->appointmentDuration($appointmentType),
                $appointmentId
            )) {
                throw new RuntimeException('PATIENT_SLOT_TAKEN');
            }

            $dayStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' 00:00:00');
            $dayEnd = $dayStart->addDays(1);
            $appointmentsOnDay = $appointmentsTable->find()
                ->where([
                    'scheduled_at >=' => $dayStart,
                    'scheduled_at <' => $dayEnd,
                    'status NOT IN' => ['cancelled', 'no_show'],
                    'id !=' => $appointmentId,
                ])
                ->count();
            if ($appointmentsOnDay >= (int)$settings->max_patients_per_day) {
                throw new RuntimeException('DAILY_CAPACITY_REACHED');
            }

            $appointment->scheduled_at = $scheduledAt;
            $appointment->doctor_schedule_id = (int)$selectedSlot['doctor_schedule_id'];
            $appointment->room_snapshot = (string)$selectedSlot['room'];
            $appointment->status = $settings->require_admin_approval ? 'pending' : 'confirmed';
            $appointmentsTable->saveOrFail($appointment, ['atomic' => false]);
            $notifications = new AppointmentNotificationService();
            $version = $notifications->incrementNotificationVersion($appointmentId);
            $notifications->supersedePendingAppointmentEmails(
                $appointmentId,
                $version
            );
            if ($appointment->status === 'confirmed' && $settings->auto_email_confirmation) {
                $notifications->queueRescheduled($appointmentId);
            }
            if ($actorUserId !== null) {
                $this->writeAppointmentAudit(
                    $connection,
                    $auditFailure,
                    $actorUserId,
                    'reschedule_appointment',
                    $appointmentId,
                    [
                        'actor_role' => $actorRole,
                        'previous_scheduled_at' => $previousScheduledAt,
                        'scheduled_at' => $appointment->scheduled_at->toIso8601String(),
                        'previous_status' => $previousStatus,
                        'status' => (string)$appointment->status,
                    ]
                );
            }

            return $appointment->toArray();
        }, $auditFailure);
    }

    private function assertAppointmentTransactionAvailable(Connection $connection): void
    {
        if ($connection->inTransaction() || $connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('APPOINTMENT_TRANSACTION_ALREADY_ACTIVE');
        }
    }

    private function writeAppointmentAudit(
        Connection $connection,
        ?Throwable &$auditFailure,
        int $actorUserId,
        string $action,
        int $appointmentId,
        array $metadata
    ): void {
        try {
            $logger = new AuditLogger();
            $logger->setTableLocator($this->getTableLocator());
            $logger->forTransaction($connection)->log(
                $connection,
                $actorUserId,
                $action,
                'Appointment',
                $appointmentId,
                $metadata,
                null
            );
        } catch (Throwable $exception) {
            $auditFailure = $exception;
            throw new LogicException('APPOINTMENT_AUDIT_FAILED', 0, $exception);
        }
    }

    private function appointmentTransaction(
        Connection $connection,
        \Closure $callback,
        ?Throwable &$auditFailure
    ): mixed {
        try {
            return $connection->transactional($callback);
        } catch (Throwable $exception) {
            if ($auditFailure !== null) {
                Log::error(sprintf(
                    'Appointment audit failure interrupted transaction: cause=%s',
                    $exception::class
                ));
            }

            throw $exception;
        }
    }

    private function getClinicSettings(): \Cake\ORM\Entity
    {
        return $this->getTableLocator()->get('ClinicSettings')->find()->firstOrFail();
    }

    private function syncPatientProfileFromBookingForm(int $patientId, array $data): void
    {
        $patientsTable = $this->getTableLocator()->get('Patients');
        $usersTable = $this->getTableLocator()->get('Users');
        $allergiesTable = $this->getTableLocator()->get('PatientAllergies');
        $patient = $patientsTable->get($patientId);
        $patchable = array_intersect_key($data, array_flip([
            'full_name', 'date_of_birth', 'gender', 'address', 'blood_type',
        ]));

        if ($patchable !== []) {
            $patientsTable->patchEntity($patient, $patchable);
            $patientsTable->saveOrFail($patient);
        }
        if (array_key_exists('phone', $data)) {
            $user = $usersTable->get((int)$patient->user_id);
            $user->phone = trim((string)$data['phone']);
            $usersTable->saveOrFail($user);
        }
        if (!array_key_exists('allergies', $data)) {
            return;
        }

        $requestedAllergies = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string)$data['allergies'])),
            static fn(string $allergen): bool => $allergen !== ''
        )));
        $requestedByNormalizedName = [];
        foreach ($requestedAllergies as $allergen) {
            $requestedByNormalizedName[mb_strtolower($allergen, 'UTF-8')] = $allergen;
        }

        $existingAllergies = $allergiesTable->find()
            ->where(['patient_id' => $patientId])
            ->all();
        $existingByNormalizedName = [];
        foreach ($existingAllergies as $allergy) {
            $key = mb_strtolower(trim((string)$allergy->allergen), 'UTF-8');
            if (!isset($requestedByNormalizedName[$key])) {
                $allergiesTable->deleteOrFail($allergy);
                continue;
            }
            $existingByNormalizedName[$key] = true;
        }
        foreach ($requestedByNormalizedName as $key => $allergen) {
            if (!isset($existingByNormalizedName[$key])) {
                $allergiesTable->saveOrFail($allergiesTable->newEntity([
                    'patient_id' => $patientId,
                    'allergen' => $allergen,
                ]));
            }
        }
    }

    private function formatClinicTime(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i:s');
        }

        return substr((string)$value, 0, 8);
    }
}