<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;

/**
 * Hồ sơ bệnh án. Chỉ hiển thị cho bệnh nhân khi bác sĩ đã publish (is_published=true),
 * theo đúng yêu cầu "chỉ hiển thị khi bác sĩ đã hoàn tất và công bố kết quả".
 */
class MedicalRecordsController extends AppController
{
    /** Lịch sử khám của bệnh nhân đang đăng nhập (chỉ các hồ sơ đã công bố) */
    public function index()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $records = $this->fetchTable('MedicalRecords')->find()
            ->contain(['Appointments.Specialties', 'Doctors.DoctorProfiles'])
            ->matching('Appointments', function ($q) use ($patient) {
                return $q->where(['Appointments.patient_id' => $patient->id]);
            })
            ->where(['MedicalRecords.is_published' => true])
            ->order(['MedicalRecords.created_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['medical_records' => $records]);
    }

    public function view($id)
    {
        $table = $this->fetchTable("MedicalRecords");
        $record = $table->get($id, contain: [
            "Appointments.Patients", "Appointments.Specialties", "Doctors.DoctorProfiles",
            "Prescriptions.PrescriptionItems", "MedicalRecordLabResults",
        ]);

        $role = $this->currentUserRole();
        if ($role === "patient") {
            $patient = $this->fetchTable("Patients")->find()->where(["user_id" => $this->currentUserId()])->first();
            if (!$patient || $record->appointment->patient_id !== $patient->id) {
                $this->requireRole([]);
            }
            if (!$record->is_published) {
                return $this->respondError("Kết quả khám chưa được bác sĩ công bố.", 403);
            }
        }

        return $this->respond(["medical_record" => $record]);
    }

    /** Bác sĩ tạo hồ sơ bệnh án sau khi khám */
    public function add()
    {
        $this->requireRole(["doctor"]);
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();

        $data = $this->request->getData();
        $data["doctor_id"] = $doctor->id;

        $table = $this->fetchTable("MedicalRecords");
        $entity = $table->newEntity($data);
        $table->saveOrFail($entity);

        return $this->respond(["medical_record" => $entity], 201);
    }

    /** Bác sĩ công bố kết quả cho bệnh nhân xem */
    public function publish($id)
    {
        $this->requireRole(["doctor"]);
        $table = $this->fetchTable("MedicalRecords");
        $record = $table->get($id);
        $record->is_published = true;
        $record->published_at = FrozenTime::now();
        $table->saveOrFail($record);

        return $this->respond(["message" => "Đã công bố kết quả khám cho bệnh nhân."]);
    }
}