<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use Cake\Event\EventInterface;

/**
 * "Hồ sơ bệnh nhân" từ góc nhìn bác sĩ - chỉ hiển thị bệnh nhân đã từng đặt
 * lịch với bác sĩ này (không cho xem toàn bộ bệnh nhân hệ thống).
 */
class PatientsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    public function index()
    {
        $doctor = $this->currentDoctor();
        $appointmentsTable = $this->fetchTable('Appointments');

        $patientIds = $appointmentsTable->find()
            ->select(['patient_id'])
            ->where(['doctor_id' => $doctor->id])
            ->distinct(['patient_id'])
            ->all()
            ->extract('patient_id')
            ->toArray();

        if (empty($patientIds)) {
            return $this->respond(['patients' => []]);
        }

        $patientsTable = $this->fetchTable('Patients');
        $patients = $patientsTable->find()
            ->where(['Patients.id IN' => $patientIds])
            ->contain(['Users'])
            ->all()
            ->toArray();

        // Gắn số lần khám với BÁC SĨ NÀY (không phải tổng toàn hệ thống)
        $visitCounts = $appointmentsTable->find()
            ->select(['patient_id' => 'patient_id', 'total' => $appointmentsTable->find()->func()->count('*')])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.patient_id IN' => $patientIds,
            ])
            ->group('Appointments.patient_id')
            ->all()
            ->indexBy('patient_id')
            ->toArray();

        foreach ($patients as $p) {
            $p->visit_count = isset($visitCounts[$p->id]) ? (int)$visitCounts[$p->id]->total : 0;
        }

        return $this->respond(['patients' => $patients]);
    }

    public function view($patientId)
    {
        $doctor = $this->currentDoctor();
        $appointmentsTable = $this->fetchTable('Appointments');

        // Chỉ cho xem nếu bệnh nhân này đã từng khám với bác sĩ đang đăng nhập
        $hasHistory = $appointmentsTable->find()
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.patient_id' => $patientId,
            ])
            ->count();
        if ($hasHistory === 0) {
            $this->requireRole([]); // ném UnauthorizedException
        }

        $patient = $this->fetchTable('Patients')->get($patientId, contain: [
            'Users', 'PatientAllergies', 'PatientMedicalHistory', 'PatientMedications',
        ]);

        $visitHistory = $appointmentsTable->find()
            ->contain(['MedicalRecords'])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.patient_id' => $patientId,
            ])
            ->order(['Appointments.scheduled_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond([
            'patient' => $patient,
            'visit_history' => $visitHistory,
        ]);
    }
}