<?php
declare(strict_types=1);

namespace App\Service;

use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

class ClinicQueueService
{
    use LocatorAwareTrait;

    private const DEFAULT_EXAM_TIME_MINUTES = 15;
    private const BUFFER_TIME_MINUTES = 2;
    private const LATE_GRACE_MINUTES = 10;

    public function queueForDoctor(int $doctorId, string $date): array
    {
        $dayStart = FrozenTime::parse($date . ' 00:00:00');
        $dayEnd = $dayStart->addDays(1);
        $this->markMissedAppointmentsLate($doctorId, $dayStart, $dayEnd);

        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $appointments = $appointmentsTable->find()
            ->where([
                'doctor_id' => $doctorId,
                'scheduled_at >=' => $dayStart,
                'scheduled_at <' => $dayEnd,
                'status IN' => ['checked_in', 'in_progress'],
            ])
            ->contain(['Patients', 'Specialties'])
            ->all()
            ->toArray();

        $currentExam = null;
        $waiting = [];
        foreach ($appointments as $appointment) {
            if ($appointment->status === 'in_progress') {
                $currentExam = $appointment;
            } else {
                $waiting[] = $appointment;
            }
        }

        usort($waiting, fn($left, $right): int => $this->compareQueueEntries($left, $right));
        $effectiveServiceTime = $this->effectiveServiceTime($doctorId, $dayStart, $dayEnd);
        $remainingCurrentExam = $this->remainingCurrentExamTime($currentExam, $effectiveServiceTime);
        $now = FrozenTime::now();
        $queue = [];
        foreach ($waiting as $index => $appointment) {
            $estimatedWait = $remainingCurrentExam + ($index * $effectiveServiceTime);
            $minutesUntilScheduled = max(0, (int)ceil(
                ((new FrozenTime($appointment->scheduled_at))->getTimestamp() - $now->getTimestamp()) / 60
            ));
            $estimatedWait = max($estimatedWait, $minutesUntilScheduled);
            if ($estimatedWait < 1 && $index > 0) {
                $estimatedWait = 2;
            }
            $queue[] = [
                'appointment' => $appointment->toArray(),
                'patients_ahead_count' => $index,
                'estimated_wait_minutes' => max(0, (int)round($estimatedWait)),
                'estimated_call_time' => $now->addMinutes((int)round($estimatedWait))->format('H:i'),
            ];
        }

        $lateAppointments = $appointmentsTable->find()
            ->where([
                'doctor_id' => $doctorId,
                'scheduled_at >=' => $dayStart,
                'scheduled_at <' => $dayEnd,
                'status' => 'late',
            ])
            ->contain(['Patients', 'Specialties'])
            ->order(['scheduled_at' => 'ASC'])
            ->all()
            ->toArray();

        return [
            'doctor_id' => $doctorId,
            'date' => $date,
            'average_exam_minutes' => $effectiveServiceTime - self::BUFFER_TIME_MINUTES,
            'current_exam' => $currentExam?->toArray(),
            'queue' => $queue,
            'late_appointments' => array_map(
                static fn($appointment): array => $appointment->toArray(),
                $lateAppointments
            ),
        ];
    }

    public function dispatchNext(int $doctorId, string $date): array
    {
        $dayStart = FrozenTime::parse($date . ' 00:00:00');
        $dayEnd = $dayStart->addDays(1);
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $connection = $appointmentsTable->getConnection();

        $next = $connection->transactional(function () use (
            $appointmentsTable,
            $connection,
            $doctorId,
            $dayStart,
            $dayEnd
        ) {
            $connection->execute(
                'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                ['doctor_id' => $doctorId]
            );
            $this->markMissedAppointmentsLate($doctorId, $dayStart, $dayEnd);

            $currentExam = $appointmentsTable->find()
                ->where(['doctor_id' => $doctorId, 'status' => 'in_progress'])
                ->first();
            if ($currentExam) {
                throw new RuntimeException('EXAM_IN_PROGRESS');
            }

            $now = FrozenTime::now();
            $candidates = $appointmentsTable->find()
                ->where([
                    'doctor_id' => $doctorId,
                    'scheduled_at >=' => $dayStart,
                    'scheduled_at <' => $dayEnd,
                    'status' => 'checked_in',
                ])
                ->contain(['Patients', 'Specialties'])
                ->all()
                ->toArray();
            usort($candidates, fn($left, $right): int => $this->compareQueueEntries($left, $right));

            $nextAppointment = null;
            foreach ($candidates as $candidate) {
                $priority = $this->queuePriority($candidate, $now);
                $isWalkInNotYetDue = $candidate->booking_source === 'walk_in'
                    && (new FrozenTime($candidate->scheduled_at)) > $now;
                if ($priority < 3 && !$isWalkInNotYetDue) {
                    $nextAppointment = $candidate;
                    break;
                }
            }
            if (!$nextAppointment) {
                throw new RuntimeException('NO_PATIENT_READY');
            }

            $nextAppointment->status = 'in_progress';
            $nextAppointment->started_at = $now;
            $appointmentsTable->saveOrFail($nextAppointment);

            return $nextAppointment->toArray();
        });

        return [
            'appointment' => $next,
            'queue' => $this->queueForDoctor($doctorId, $date),
        ];
    }

    private function markMissedAppointmentsLate(int $doctorId, FrozenTime $dayStart, FrozenTime $dayEnd): void
    {
        $this->getTableLocator()->get('Appointments')->updateAll(
            ['status' => 'late'],
            [
                'doctor_id' => $doctorId,
                'scheduled_at >=' => $dayStart,
                'scheduled_at <' => $dayEnd,
                'scheduled_at <=' => FrozenTime::now()->subMinutes(self::LATE_GRACE_MINUTES),
                'status' => 'confirmed',
            ]
        );
    }

    private function effectiveServiceTime(int $doctorId, FrozenTime $dayStart, FrozenTime $dayEnd): int
    {
        $completed = $this->getTableLocator()->get('Appointments')->find()
            ->where([
                'doctor_id' => $doctorId,
                'status' => 'completed',
                'completed_at >=' => $dayStart,
                'completed_at <' => $dayEnd,
            ])
            ->order(['completed_at' => 'DESC'])
            ->limit(5)
            ->all()
            ->toArray();

        if ($completed === []) {
            return self::DEFAULT_EXAM_TIME_MINUTES + self::BUFFER_TIME_MINUTES;
        }

        $durations = array_map(static function ($appointment): int {
            $start = $appointment->started_at ?? $appointment->checked_in_at;
            if (!$start || !$appointment->completed_at) {
                return max(1, (int)$appointment->duration_minutes);
            }
            return max(1, (int)ceil(
                ((new FrozenTime($appointment->completed_at))->getTimestamp()
                    - (new FrozenTime($start))->getTimestamp()) / 60
            ));
        }, $completed);

        return (int)round(array_sum($durations) / count($durations)) + self::BUFFER_TIME_MINUTES;
    }

    private function remainingCurrentExamTime($currentExam, int $effectiveServiceTime): int
    {
        if (!$currentExam) {
            return 0;
        }
        $start = $currentExam->started_at ?? $currentExam->checked_in_at;
        if (!$start) {
            return self::BUFFER_TIME_MINUTES;
        }
        $elapsedMinutes = max(0, (int)floor(
            (FrozenTime::now()->getTimestamp() - (new FrozenTime($start))->getTimestamp()) / 60
        ));

        return $elapsedMinutes < $effectiveServiceTime
            ? $effectiveServiceTime - $elapsedMinutes
            : 3;
    }

    private function compareQueueEntries($left, $right): int
    {
        $now = FrozenTime::now();
        $priority = $this->queuePriority($left, $now) <=> $this->queuePriority($right, $now);
        if ($priority !== 0) {
            return $priority;
        }

        if ($this->queuePriority($left, $now) === 0) {
            return (new FrozenTime($left->scheduled_at)) <=> (new FrozenTime($right->scheduled_at));
        }

        if ($this->queuePriority($left, $now) === 3) {
            return (new FrozenTime($left->scheduled_at)) <=> (new FrozenTime($right->scheduled_at));
        }

        $leftArrival = $left->checked_in_at ? new FrozenTime($left->checked_in_at) : new FrozenTime($left->created_at);
        $rightArrival = $right->checked_in_at ? new FrozenTime($right->checked_in_at) : new FrozenTime($right->created_at);

        return $leftArrival <=> $rightArrival;
    }

    private function queuePriority($appointment, FrozenTime $now): int
    {
        if ($appointment->booking_source === 'walk_in') {
            return 1;
        }

        $isLate = $appointment->checked_in_at
            && (new FrozenTime($appointment->checked_in_at))
                >= (new FrozenTime($appointment->scheduled_at))->addMinutes(self::LATE_GRACE_MINUTES);
        if ($isLate) {
            return 2;
        }

        return (new FrozenTime($appointment->scheduled_at)) <= $now ? 0 : 3;
    }
}
