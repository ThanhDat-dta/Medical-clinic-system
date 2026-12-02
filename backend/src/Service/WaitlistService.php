<?php
declare(strict_types=1);

namespace App\Service;

use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

class WaitlistService
{
    use LocatorAwareTrait;

    private const SHIFTS = ['morning', 'afternoon', 'evening'];
    private const APPOINTMENT_TYPES = [
        'quick_followup', 'regular', 'first_visit', 'deep_consultation', 'emergency', 'internal',
    ];

    public function join(int $patientId, int $doctorId, string $date, string $shift, string $appointmentType): array
    {
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date || $parsedDate->format('Y-m-d') <= FrozenTime::now()->format('Y-m-d')) {
            throw new RuntimeException('INVALID_WAITLIST_DATE');
        }
        if (!in_array($shift, self::SHIFTS, true) || !in_array($appointmentType, self::APPOINTMENT_TYPES, true)) {
            throw new RuntimeException('INVALID_WAITLIST_PREFERENCES');
        }

        $doctorsTable = $this->getTableLocator()->get('Doctors');
        $doctor = $doctorsTable->find()->where(['id' => $doctorId, 'employment_status' => 'active'])->first();
        if (!$doctor) {
            throw new RuntimeException('DOCTOR_NOT_AVAILABLE');
        }

        $waitlistTable = $this->getTableLocator()->get('AppointmentWaitlist');
        $connection = $waitlistTable->getConnection();
        $connection->transactional(function () use (
            $connection,
            $waitlistTable,
            $patientId,
            $doctorId,
            $date,
            $shift,
            $appointmentType
        ): void {
            $connection->execute(
                'SELECT pg_advisory_xact_lock(5, CAST(:patient_id AS INTEGER))',
                ['patient_id' => $patientId]
            );
            if ($waitlistTable->exists([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'desired_date' => $date,
                'desired_shift' => $shift,
                'status IN' => ['waiting', 'offered'],
            ])) {
                throw new RuntimeException('WAITLIST_ALREADY_JOINED');
            }

            $waitlistTable->saveOrFail($waitlistTable->newEntity([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'desired_date' => $date,
                'desired_shift' => $shift,
                'appointment_type' => $appointmentType,
                'status' => 'waiting',
            ]));
        });

        $this->dispatchOffers();
        return $this->findPatientEntry($patientId, $doctorId, $date, $shift);
    }

    public function entriesForPatient(int $patientId): array
    {
        return $this->getTableLocator()->get('AppointmentWaitlist')->find()
            ->contain(['Doctors.DoctorProfiles', 'Doctors.Specialties'])
            ->where(['patient_id' => $patientId, 'status IN' => ['waiting', 'offered']])
            ->order(['AppointmentWaitlist.created_at' => 'DESC'])
            ->limit(50)
            ->all()
            ->toArray();
    }

    public function cancel(int $patientId, int $entryId): void
    {
        $table = $this->getTableLocator()->get('AppointmentWaitlist');
        $table->getConnection()->transactional(function ($connection) use ($table, $patientId, $entryId): void {
            $connection->execute(
                'SELECT id FROM appointment_waitlist WHERE id = :id AND patient_id = :patient_id FOR UPDATE',
                ['id' => $entryId, 'patient_id' => $patientId]
            );
            $entry = $table->find()
                ->where([
                    'id' => $entryId,
                    'patient_id' => $patientId,
                    'status IN' => ['waiting', 'offered'],
                ])
                ->first();
            if (!$entry) {
                throw new RuntimeException('WAITLIST_ENTRY_NOT_FOUND');
            }

            $entry->status = 'cancelled';
            $table->saveOrFail($entry);
        });
    }

    public function accept(int $patientId, int $entryId): array
    {
        $table = $this->getTableLocator()->get('AppointmentWaitlist');
        $connection = $table->getConnection();

        $result = $connection->transactional(function () use ($connection, $table, $patientId, $entryId): array {
            $connection->execute(
                'SELECT id FROM appointment_waitlist WHERE id = :id AND patient_id = :patient_id FOR UPDATE',
                ['id' => $entryId, 'patient_id' => $patientId]
            );
            $entry = $table->find()
                ->where(['id' => $entryId, 'patient_id' => $patientId])
                ->first();
            if (!$entry || $entry->status !== 'offered') {
                return ['error' => 'WAITLIST_OFFER_NOT_AVAILABLE'];
            }
            if (!$entry->offer_expires_at || $entry->offer_expires_at <= FrozenTime::now()) {
                $entry->status = 'expired';
                $table->saveOrFail($entry);
                return ['error' => 'WAITLIST_OFFER_EXPIRED'];
            }

            $doctor = $this->getTableLocator()->get('Doctors')->get($entry->doctor_id);
            $appointment = (new AppointmentService())->bookAppointment([
                'patient_id' => $patientId,
                'doctor_id' => (int)$entry->doctor_id,
                'specialty_id' => $doctor->primary_specialty_id,
                'appointment_type' => $entry->appointment_type,
                'scheduled_at' => $entry->offered_slot_at->toDateTimeString(),
                'patient_note' => 'Đặt lịch từ hàng chờ.',
                'waitlist_id' => $entryId,
            ]);

            $entry->status = 'converted';
            $table->saveOrFail($entry);
            return ['appointment' => $appointment];
        });

        if (isset($result['error'])) {
            throw new RuntimeException($result['error']);
        }

        return $result['appointment'];
    }

    public function dispatchOffers(): int
    {
        $table = $this->getTableLocator()->get('AppointmentWaitlist');
        $now = FrozenTime::now();
        $table->updateAll(
            ['status' => 'expired'],
            ['status' => 'offered', 'offer_expires_at <=' => $now]
        );

        $candidates = $table->find()
            ->select(['id'])
            ->where(['status' => 'waiting', 'desired_date >=' => $now->format('Y-m-d')])
            ->order(['created_at' => 'ASC'])
            ->limit(100)
            ->all();
        $offeredCount = 0;

        foreach ($candidates as $candidate) {
            $wasOffered = $table->getConnection()->transactional(function ($connection) use ($table, $candidate): bool {
                $locked = $connection->execute(
                    'SELECT id FROM appointment_waitlist WHERE id = :id AND status = :status FOR UPDATE SKIP LOCKED',
                    ['id' => $candidate->id, 'status' => 'waiting']
                )->fetch('assoc');
                if (!$locked) {
                    return false;
                }

                $entry = $table->get($candidate->id);
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(4, CAST(:date_key AS INTEGER))',
                    ['date_key' => (int)str_replace('-', '', (string)$entry->desired_date)]
                );
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                    ['doctor_id' => (int)$entry->doctor_id]
                );
                $date = FrozenTime::parse((string)$entry->desired_date);
                $slots = (new AppointmentService())->findAvailableSlots(
                    (int)$entry->doctor_id,
                    $date,
                    (string)$entry->appointment_type
                );
                $offeredSlots = $table->find()
                    ->select(['offered_slot_at'])
                    ->where([
                        'doctor_id' => $entry->doctor_id,
                        'desired_date' => $entry->desired_date,
                        'status' => 'offered',
                        'offer_expires_at >' => FrozenTime::now(),
                    ])
                    ->all()
                    ->extract('offered_slot_at')
                    ->map(static fn($slot): string => (new FrozenTime($slot))->toIso8601String())
                    ->toArray();

                foreach ($slots as $slot) {
                    $slotStart = new FrozenTime($slot['start']);
                    if (!$this->matchesShift($slotStart, (string)$entry->desired_shift)
                        || in_array($slotStart->toIso8601String(), $offeredSlots, true)) {
                        continue;
                    }

                    $entry->status = 'offered';
                    $entry->offered_slot_at = $slotStart;
                    $entry->offer_expires_at = FrozenTime::now()->addMinutes(5);
                    $table->saveOrFail($entry);

                    $patient = $this->getTableLocator()->get('Patients')->get($entry->patient_id);
                    (new InAppNotificationService())->notifyUser(
                        (int)$patient->user_id,
                        'waitlist_slot_offered',
                        'Có khung giờ khám vừa trống',
                        sprintf(
                            'Bác sĩ đã có chỗ trống lúc %s ngày %s. Hãy xác nhận trong vòng 5 phút.',
                            $slotStart->format('H:i'),
                            $slotStart->format('d/m/Y')
                        )
                    );
                    return true;
                }

                return false;
            });
            if ($wasOffered) {
                $offeredCount++;
            }
        }

        return $offeredCount;
    }

    private function findPatientEntry(int $patientId, int $doctorId, string $date, string $shift): array
    {
        return $this->getTableLocator()->get('AppointmentWaitlist')->find()
            ->where([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'desired_date' => $date,
                'desired_shift' => $shift,
                'status IN' => ['waiting', 'offered'],
            ])
            ->firstOrFail()
            ->toArray();
    }

    private function matchesShift(FrozenTime $slot, string $shift): bool
    {
        $hour = (int)$slot->format('G');
        return match ($shift) {
            'morning' => $hour < 12,
            'afternoon' => $hour >= 12 && $hour < 17,
            'evening' => $hour >= 17,
            default => false,
        };
    }
}
