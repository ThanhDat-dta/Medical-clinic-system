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
        ?int $ignoreHoldId = null
    ): array
    {
        $duration = $this->appointmentDuration($appointmentType);
        $schedulesTable = $this->getTableLocator()->get('DoctorSchedules');
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $settings = $this->getClinicSettings();
        $clinicOpeningTime = $this->formatClinicTime($settings->opening_time);
        $clinicClosingTime = $this->formatClinicTime($settings->closing_time);
        if (!$settings->allow_online_booking) {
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
                } else {
                    $isTaken = true;
                }

                if (!$isTaken && $cursor->isFuture()) {
                    $slots[] = [
                        'start' => $cursor->toIso8601String(),
                        'end' => $appointmentEnd->toIso8601String(),
                        'shift' => $schedule->shift,
                    ];
                }

                $cursor = $slotEnd;
                $generated++;
            }
        }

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
            $holdsTable->deleteAll(['patient_id' => $patientId]);
            $slots = $this->findAvailableSlots($doctorId, $scheduledAt, $appointmentType);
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
    public function bookAppointment(array $data): array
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

        return $appointmentsTable->getConnection()->transactional(function () use (
            $appointmentsTable,
            $data,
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
            $isAvailable = false;
            foreach ($availableSlots as $slot) {
                if ((new FrozenTime($slot['start']))->getTimestamp() === $requestedTimestamp) {
                    $isAvailable = true;
                    break;
                }
            }
            if (!$isAvailable) {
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
                'status' => $settings->require_admin_approval ? 'pending' : 'confirmed',
                'patient_note' => $data['patient_note'] ?? null,
            ]);

            if (!$appointmentsTable->save($entity)) {
                throw new RuntimeException('VALIDATION_FAILED');
            }
            if ($holdId !== null) {
                $this->getTableLocator()->get('AppointmentSlotHolds')->deleteOrFail($hold);
            }

            return $entity->toArray();
        });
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
                    'status NOT IN' => ['cancelled', 'no_show', 'late'],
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

        $scheduledAt = new FrozenTime($newScheduledAt);
        if ($scheduledAt <= FrozenTime::now()) {
            throw new RuntimeException('APPOINTMENT_IN_PAST');
        }
        $appointmentType = (string)$appointment->appointment_type;

        return $appointmentsTable->getConnection()->transactional(function () use (
            $appointmentsTable,
            $appointment,
            $appointmentId,
            $scheduledAt,
            $appointmentType
        ): array {
            $settings = $this->getClinicSettings();
            if (!$settings->allow_online_booking) {
                throw new RuntimeException('ONLINE_BOOKING_DISABLED');
            }
            $duration = $this->appointmentDuration($appointmentType);
            $appointmentEnd = $scheduledAt->addMinutes($duration);
            if ($scheduledAt->format('H:i:s') < $this->formatClinicTime($settings->opening_time)
                || $appointmentEnd->format('Y-m-d') !== $scheduledAt->format('Y-m-d')
                || $appointmentEnd->format('H:i:s') > $this->formatClinicTime($settings->closing_time)) {
                throw new RuntimeException('OUTSIDE_CLINIC_HOURS');
            }

            $connection = $appointmentsTable->getConnection();
            $connection->execute(
                'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                ['date_key' => (int)$scheduledAt->format('Ymd')]
            );
            $this->lockBookingResources(
                $appointmentsTable->getConnection(),
                (int)$appointment->doctor_id,
                (int)$appointment->patient_id
            );

            $availableSlots = $this->findAvailableSlots(
                (int)$appointment->doctor_id,
                $scheduledAt,
                $appointmentType,
                $appointmentId
            );
            $requestedTimestamp = $scheduledAt->getTimestamp();
            $isAvailable = false;
            foreach ($availableSlots as $slot) {
                if ((new FrozenTime($slot['start']))->getTimestamp() === $requestedTimestamp) {
                    $isAvailable = true;
                    break;
                }
            }
            if (!$isAvailable) {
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
            $appointment->status = $settings->require_admin_approval ? 'pending' : 'confirmed';
            $appointmentsTable->saveOrFail($appointment);

            return $appointment->toArray();
        });
    }

    private function getClinicSettings(): \Cake\ORM\Entity
    {
        return $this->getTableLocator()->get('ClinicSettings')->find()->firstOrFail();
    }

    private function formatClinicTime(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i:s');
        }

        return substr((string)$value, 0, 8);
    }
}