<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

class PatientsController extends AppController
{
    private const PAGE_SIZE = 25;
    private const ACTIVE_APPOINTMENT_STATUSES = ['pending', 'confirmed', 'checked_in', 'in_progress', 'completed', 'late'];

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
        $this->requireActiveDoctor();
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function hasPatientScope(int $doctorId, int $patientId): bool
    {
        return $this->fetchTable('Appointments')->exists([
            'doctor_id' => $doctorId,
            'patient_id' => $patientId,
            'status IN' => self::ACTIVE_APPOINTMENT_STATUSES,
        ]);
    }

    public function index()
    {
        $doctor = $this->currentDoctor();
        $requestQuery = $this->request->getQueryParams();
        $page = filter_var($requestQuery['page'] ?? 1, FILTER_VALIDATE_INT);
        $pageSize = filter_var($requestQuery['page_size'] ?? self::PAGE_SIZE, FILTER_VALIDATE_INT);
        $search = trim((string)($requestQuery['search'] ?? ''));
        if ($page === false || $page < 1 || $pageSize === false || $pageSize < 1 || $pageSize > 100) {
            return $this->respondError('Thông tin phân trang không hợp lệ.', 422);
        }

        $patientsTable = $this->fetchTable('Patients');
        $patientsQuery = $patientsTable->find()
            ->select([
                'Patients.id',
                'Patients.user_id',
                'Patients.patient_code',
                'Patients.full_name',
                'Patients.date_of_birth',
                'Patients.gender',
                'Patients.avatar',
            ])
            ->innerJoin(
                ['ScopedAppointments' => 'appointments'],
                ['ScopedAppointments.patient_id = Patients.id']
            )
            ->where([
                'ScopedAppointments.doctor_id' => $doctor->id,
                'ScopedAppointments.status IN' => self::ACTIVE_APPOINTMENT_STATUSES,
            ])
            ->contain([
                'Users' => function ($query) {
                    return $query->select(['Users.id', 'Users.email', 'Users.phone']);
                },
            ])
            ->distinct()
            ->order(['Patients.full_name' => 'ASC', 'Patients.id' => 'ASC']);

        if ($search !== '') {
            $term = '%' . $search . '%';
            $patientsQuery->leftJoinWith('Users');
            $patientsQuery->where([
                'OR' => [
                    'Patients.full_name ILIKE' => $term,
                    'Patients.patient_code ILIKE' => $term,
                    'Users.email ILIKE' => $term,
                    'Users.phone ILIKE' => $term,
                ],
            ]);
        }

        $total = (clone $patientsQuery)->count();
        $patients = $patientsQuery
            ->limit($pageSize)
            ->offset(($page - 1) * $pageSize)
            ->all()
            ->toArray();
        $patientIds = array_map(static fn($patient): int => (int)$patient->id, $patients);

        $visitCounts = [];
        if ($patientIds !== []) {
            $appointmentsTable = $this->fetchTable('Appointments');
            $counts = $appointmentsTable->find()
                ->select([
                    'patient_id' => 'Appointments.patient_id',
                    'total' => $appointmentsTable->find()->func()->count('*'),
                ])
                ->where([
                    'Appointments.doctor_id' => $doctor->id,
                    'Appointments.patient_id IN' => $patientIds,
                    'Appointments.status IN' => self::ACTIVE_APPOINTMENT_STATUSES,
                ])
                ->group(['Appointments.patient_id'])
                ->all();
            foreach ($counts as $count) {
                $visitCounts[(int)$count->patient_id] = (int)$count->total;
            }
        }

        foreach ($patients as $patient) {
            $patient->visit_count = $visitCounts[(int)$patient->id] ?? 0;
        }

        $this->logSensitiveAccess('view_doctor_patient_directory', 'Patient', null, true);

        return $this->respond([
            'patients' => $patients,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $total,
                'pages' => (int)ceil($total / $pageSize),
            ],
        ]);
    }

    public function view($patientId)
    {
        $doctor = $this->currentDoctor();
        $patientId = (int)$patientId;
        if (!$this->hasPatientScope((int)$doctor->id, $patientId)) {
            $this->logSensitiveAccess('view_doctor_patient', 'Patient', $patientId, false);

            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân trong phạm vi điều trị của bác sĩ.', 404);
        }

        $patient = $this->fetchTable('Patients')->get($patientId, contain: [
            'Users' => function ($query) {
                return $query->select(['Users.id', 'Users.email', 'Users.phone']);
            },
            'PatientAllergies',
            'PatientMedicalHistory',
            'PatientMedications',
        ]);

        $visitHistory = $this->fetchTable('Appointments')->find()
            ->contain([
                'MedicalRecords' => static fn($query) => $query->where(['MedicalRecords.doctor_id' => $doctor->id]),
                'Specialties',
            ])
            ->where([
                'Appointments.doctor_id' => $doctor->id,
                'Appointments.patient_id' => $patientId,
                'Appointments.status IN' => self::ACTIVE_APPOINTMENT_STATUSES,
            ])
            ->order(['Appointments.scheduled_at' => 'DESC'])
            ->all()
            ->toArray();

        $this->logSensitiveAccess('view_doctor_patient', 'Patient', $patientId, true);

        return $this->respond([
            'patient' => $patient,
            'visit_history' => $visitHistory,
        ]);
    }

    public function addMedicalHistory($patientId)
    {
        $doctor = $this->currentDoctor();
        $patientId = (int)$patientId;
        if (!$this->hasPatientScope((int)$doctor->id, $patientId)) {
            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân trong phạm vi điều trị của bác sĩ.', 404);
        }

        $data = $this->request->getData();
        $name = trim((string)($data['condition_name'] ?? ''));
        $historyType = (string)($data['history_type'] ?? '');
        if ($name === '' || mb_strlen($name) > 255) {
            return $this->respondError('Tên bệnh hoặc thông tin y tế là bắt buộc và không quá 255 ký tự.', 422);
        }
        if (!in_array($historyType, [
            'condition', 'chronic_condition', 'surgical_history', 'family_history', 'medical_note',
        ], true)) {
            return $this->respondError('Loại tiền sử y tế không hợp lệ.', 422);
        }
        if (isset($data['status']) && !in_array($data['status'], ['active', 'resolved', 'chronic'], true)) {
            return $this->respondError('Trạng thái tiền sử y tế không hợp lệ.', 422);
        }
        if (isset($data['diagnosed_at']) && $data['diagnosed_at'] !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$data['diagnosed_at']);
            if (!$date || $date->format('Y-m-d') !== $data['diagnosed_at'] || $date > new \DateTimeImmutable('today')) {
                return $this->respondError('Ngày ghi nhận không hợp lệ.', 422);
            }
        }
        if (isset($data['notes']) && mb_strlen(trim((string)$data['notes'])) > 2000) {
            return $this->respondError('Ghi chú y tế không được vượt quá 2000 ký tự.', 422);
        }

        $table = $this->fetchTable('PatientMedicalHistory');
        $history = $table->newEntity([
            'patient_id' => $patientId,
            'condition_name' => $name,
            'history_type' => $historyType,
            'diagnosed_at' => $data['diagnosed_at'] ?? null,
            'status' => $data['status'] ?? null,
            'notes' => trim((string)($data['notes'] ?? '')) ?: null,
            'source' => 'clinician_recorded',
            'verification_status' => 'verified',
            'recorded_by' => $this->currentUserId(),
            'verified_by' => $this->currentUserId(),
            'verified_at' => FrozenTime::now(),
        ]);

        $table->getConnection()->transactional(function () use ($table, $history, $patientId): void {
            $table->saveOrFail($history);
            (new AuditLogger())->log(
                $this->currentUserId(),
                'record_clinician_patient_medical_history',
                'PatientMedicalHistory',
                (int)$history->id,
                ['patient_id' => $patientId, 'source' => 'clinician_recorded'],
                $this->request->clientIp()
            );
        });

        return $this->respond(['medical_history' => $history], 201);
    }

    public function verifyMedicalHistory($patientId, $historyId)
    {
        $doctor = $this->currentDoctor();
        $patientId = (int)$patientId;
        if (!$this->hasPatientScope((int)$doctor->id, $patientId)) {
            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân trong phạm vi điều trị của bác sĩ.', 404);
        }

        $table = $this->fetchTable('PatientMedicalHistory');
        $history = $table->find()->where([
            'id' => $historyId,
            'patient_id' => $patientId,
        ])->first();
        if (!$history) {
            return $this->respondError('Không tìm thấy thông tin tiền sử.', 404);
        }
        if ($history->verification_status !== 'verified') {
            $history->verification_status = 'verified';
            $history->verified_by = $this->currentUserId();
            $history->verified_at = FrozenTime::now();
            $history->updated_at = FrozenTime::now();
            $table->getConnection()->transactional(function () use ($table, $history, $patientId): void {
                $table->saveOrFail($history);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'verify_patient_medical_history',
                    'PatientMedicalHistory',
                    (int)$history->id,
                    ['patient_id' => $patientId, 'source' => $history->source],
                    $this->request->clientIp()
                );
            });
        }

        return $this->respond(['medical_history' => $history]);
    }

    public function verifyAllergy($patientId, $allergyId)
    {
        $doctor = $this->currentDoctor();
        $patientId = (int)$patientId;
        if (!$this->hasPatientScope((int)$doctor->id, $patientId)) {
            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân trong phạm vi điều trị của bác sĩ.', 404);
        }

        $table = $this->fetchTable('PatientAllergies');
        $allergy = $table->find()->where([
            'id' => $allergyId,
            'patient_id' => $patientId,
        ])->first();
        if (!$allergy) {
            return $this->respondError('Không tìm thấy thông tin dị ứng.', 404);
        }
        if ($allergy->verification_status !== 'verified') {
            $allergy->verification_status = 'verified';
            $allergy->verified_by = $this->currentUserId();
            $allergy->verified_at = FrozenTime::now();
            $allergy->updated_at = FrozenTime::now();
            $table->getConnection()->transactional(function () use ($table, $allergy, $patientId): void {
                $table->saveOrFail($allergy);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'verify_patient_allergy',
                    'PatientAllergy',
                    (int)$allergy->id,
                    ['patient_id' => $patientId, 'source' => $allergy->source],
                    $this->request->clientIp()
                );
            });
        }

        return $this->respond(['allergy' => $allergy]);
    }
}
