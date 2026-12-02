<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

/** Trang "Tổng quan" của bác sĩ - toàn bộ số liệu tính thật từ database */
class OverviewController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
        $this->requireActiveDoctor();
    }

    public function index()
    {
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->contain(['DoctorProfiles'])
            ->firstOrFail();

        $appointmentsTable = $this->fetchTable('Appointments');
        $today = FrozenTime::now()->format('Y-m-d');

        $todayCount = $appointmentsTable->find()
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.scheduled_at >=' => "{$today} 00:00:00",
                'Appointments.scheduled_at <=' => "{$today} 23:59:59",
            ])
            ->count();

        $waitingCount = $appointmentsTable->find()
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.scheduled_at >=' => "{$today} 00:00:00",
                'Appointments.scheduled_at <=' => "{$today} 23:59:59",
                'Appointments.status IN' => ['pending', 'confirmed', 'checked_in', 'late'],
            ])
            ->count();

        $monthStart = FrozenTime::now()->startOfMonth()->toDateTimeString();
        $patientsThisMonth = $appointmentsTable->find()
            ->select(['count' => $appointmentsTable->find()->func()->count('DISTINCT patient_id')])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.status' => 'completed',
                'Appointments.scheduled_at >=' => $monthStart,
            ])
            ->first();

        $patientsTotal = $appointmentsTable->find()
            ->select(['count' => $appointmentsTable->find()->func()->count('DISTINCT patient_id')])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.status' => 'completed',
            ])
            ->first();

        $reviewsTable = $this->fetchTable('DoctorReviews');
        $reviewStats = $reviewsTable->find()
            ->select([
                'avg_rating' => $reviewsTable->find()->func()->avg('rating'),
                'review_count' => $reviewsTable->find()->func()->count('*'),
            ])
            ->where(['doctor_id' => $doctor->id])
            ->first();

        $todayAppointments = $appointmentsTable->find()
            ->contain(['Patients'])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.scheduled_at >=' => "{$today} 00:00:00",
                'Appointments.scheduled_at <=' => "{$today} 23:59:59",
            ])
            ->order(['Appointments.scheduled_at' => 'ASC'])
            ->all()
            ->toArray();

        $recentPatients = $appointmentsTable->find()
            ->contain([
                'Patients',
                'MedicalRecords' => static fn($query) => $query->where(['MedicalRecords.doctor_id' => $doctor->id]),
            ])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.status' => 'completed',
            ])
            ->order(['Appointments.scheduled_at' => 'DESC'])
            ->limit(5)
            ->all()
            ->toArray();

        return $this->respond([
            'doctor' => $doctor,
            'stats' => [
                'today_count' => $todayCount,
                'waiting_count' => $waitingCount,
                'patients_this_month' => (int)($patientsThisMonth->count ?? 0),
                'patients_total' => (int)($patientsTotal->count ?? 0),
                'rating_average' => $reviewStats && $reviewStats->review_count > 0 ? round((float)$reviewStats->avg_rating, 1) : null,
                'review_count' => (int)($reviewStats->review_count ?? 0),
            ],
            'today_appointments' => $todayAppointments,
            'recent_patients' => $recentPatients,
        ]);
    }
}