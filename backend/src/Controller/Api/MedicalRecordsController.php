<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;
use Cake\I18n\FrozenDate;
use App\Service\AppointmentNotificationService;
use App\Service\InAppNotificationService;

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
        $role = $this->currentUserRole();
        if (!in_array($role, ['patient', 'doctor', 'admin'], true)) {
            return $this->respondError('Bạn không có quyền xem hồ sơ bệnh án.', 403);
        }

        $table = $this->fetchTable("MedicalRecords");
        $record = $table->get($id, contain: [
            "Appointments.Patients", "Appointments.Specialties", "Doctors.DoctorProfiles",
            "Prescriptions.PrescriptionItems.Medications", "MedicalRecordLabResults",
        ]);

        if ($role === "patient") {
            $patient = $this->fetchTable("Patients")->find()->where(["user_id" => $this->currentUserId()])->first();
            if (!$patient || (int)$record->appointment->patient_id !== (int)$patient->id) {
                return $this->respondError('Hồ sơ bệnh án không thuộc bệnh nhân đang đăng nhập.', 403);
            }
            if (!$record->is_published) {
                return $this->respondError("Kết quả khám chưa được bác sĩ công bố.", 403);
            }
        }
        if ($role === "doctor") {
            $doctor = $this->fetchTable("Doctors")->find()
                ->where(["user_id" => $this->currentUserId()])
                ->first();
            if (!$doctor || (int)$record->doctor_id !== (int)$doctor->id) {
                return $this->respondError('Hồ sơ bệnh án không thuộc bác sĩ đang đăng nhập.', 403);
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
        $appointmentId = filter_var($data["appointment_id"] ?? null, FILTER_VALIDATE_INT);
        if (!$appointmentId || trim((string)($data["diagnosis"] ?? "")) === "") {
            return $this->respondError("Cần cung cấp lịch khám và chẩn đoán.", 422);
        }

        $appointmentsTable = $this->fetchTable("Appointments");
        $appointment = $appointmentsTable->find()
            ->where([
                "Appointments.id" => $appointmentId,
                "Appointments.doctor_id" => $doctor->id,
                "Appointments.status IN" => ["checked_in", "in_progress"],
            ])
            ->contain(["Patients.PatientAllergies"])
            ->first();
        if (!$appointment) {
            return $this->respondError("Lịch khám không tồn tại, không thuộc bác sĩ đang đăng nhập hoặc chưa bắt đầu khám.", 404);
        }

        $prescriptionItems = $data["prescription_items"] ?? [];
        if (!is_array($prescriptionItems)) {
            return $this->respondError("Danh sách thuốc kê đơn không hợp lệ.", 422);
        }
        $prescriptionWarnings = [];
        $plannedQuantityByMedication = [];
        $allergies = $appointment->patient->patient_allergies ?? [];
        foreach ($prescriptionItems as $index => $item) {
            if (!is_array($item)) {
                return $this->respondError("Danh sách thuốc kê đơn không hợp lệ.", 422);
            }
            foreach (["frequency_per_day", "duration_days"] as $numericField) {
                if (isset($item[$numericField]) &&
                    (!filter_var($item[$numericField], FILTER_VALIDATE_INT) ||
                        (int)$item[$numericField] < 1 ||
                        (int)$item[$numericField] > 32767)) {
                    return $this->respondError("Liều dùng và thời gian sử dụng phải là số nguyên dương hợp lệ.", 422);
                }
            }
            $quantityMode = (string)($item["quantity_mode"] ?? "scheduled");
            if (!in_array($quantityMode, ["scheduled", "manual"], true)) {
                return $this->respondError("Cách tính số lượng thuốc không hợp lệ.", 422);
            }
            if ($quantityMode === "scheduled") {
                if (empty($item["frequency_per_day"]) || empty($item["duration_days"])
                    || !is_numeric($item["units_per_dose"] ?? null)
                    || (float)$item["units_per_dose"] <= 0
                    || (float)$item["units_per_dose"] > 1000) {
                    return $this->respondError("Cần nhập liều mỗi lần, số lần mỗi ngày và số ngày sử dụng.", 422);
                }
                $totalQuantity = (float)$item["units_per_dose"]
                    * (int)$item["frequency_per_day"]
                    * (int)$item["duration_days"];
            } else {
                if (!is_numeric($item["total_quantity"] ?? null)
                    || (float)$item["total_quantity"] <= 0
                    || (float)$item["total_quantity"] > 999999999.999) {
                    return $this->respondError("Số lượng phát trực tiếp phải lớn hơn 0 và không vượt quá 1.000.000.", 422);
                }
                $totalQuantity = (float)$item["total_quantity"];
            }
            if ($totalQuantity <= 0 || $totalQuantity > 999999999.999) {
                return $this->respondError("Tổng số lượng thuốc không hợp lệ.", 422);
            }
            $medicationId = filter_var($item["medication_id"] ?? null, FILTER_VALIDATE_INT);
            if (!$medicationId || $medicationId < 1) {
                return $this->respondError("Thuốc trong danh mục không hợp lệ.", 422);
            }
            $medication = $this->fetchTable("Medications")->find()
                ->where([
                    "id" => $medicationId,
                    "is_active" => true,
                    "OR" => [
                        ["expiry_date IS" => null],
                        ["expiry_date >=" => FrozenDate::today()],
                    ],
                ])
                ->first();
            if (!$medication) {
                return $this->respondError("Thuốc kê đơn đã hết hạn hoặc không còn trong danh mục.", 422);
            }
            $prescriptionItems[$index]["medication_id"] = (int)$medication->id;
            $prescriptionItems[$index]["medication_name"] = $medication->name;
            $prescriptionItems[$index]["quantity_mode"] = $quantityMode;
            $prescriptionItems[$index]["units_per_dose"] = $quantityMode === "scheduled"
                ? (float)$item["units_per_dose"]
                : 1;
            $prescriptionItems[$index]["total_quantity"] = $totalQuantity;
            $plannedQuantityByMedication[$medicationId] = ($plannedQuantityByMedication[$medicationId] ?? 0) + $totalQuantity;
            foreach ($allergies as $allergy) {
                $allergen = mb_strtolower(trim((string)$allergy->allergen));
                $medicineDetails = mb_strtolower(implode(' ', [
                    $medication->name,
                    (string)$medication->generic_name,
                    (string)$medication->description,
                ]));
                if ($allergen !== '' && (
                    str_contains($medicineDetails, $allergen)
                    || str_contains($allergen, mb_strtolower($medication->name))
                    || ($medication->generic_name && str_contains($allergen, mb_strtolower($medication->generic_name)))
                )) {
                    $prescriptionWarnings[] = sprintf(
                        'Cảnh báo dị ứng: bệnh nhân khai dị ứng "%s", có thể liên quan đến thuốc %s.',
                        $allergy->allergen,
                        $medication->name
                    );
                }
            }
            foreach ($plannedQuantityByMedication as $medicationId => $plannedQuantity) {
                $medication = $this->fetchTable("Medications")->get($medicationId);
                if ((float)$medication->stock_quantity < $plannedQuantity) {
                    $prescriptionWarnings[] = sprintf(
                        'Tồn kho %s không đủ cho đơn này: cần %s %s, hiện còn %s %s.',
                        $medication->name,
                        $this->formatMedicineQuantity($plannedQuantity),
                        $medication->dispensing_unit,
                        $this->formatMedicineQuantity((float)$medication->stock_quantity),
                        $medication->dispensing_unit
                    );
                }
            }
            if (strlen((string)($item["dosage"] ?? "")) > 100) {
                return $this->respondError("Liều dùng tối đa 100 ký tự.", 422);
            }
        }
        if (isset($data["blood_pressure"]) && strlen((string)$data["blood_pressure"]) > 20) {
            return $this->respondError("Huyết áp không được vượt quá 20 ký tự.", 422);
        }
        foreach (["heart_rate" => 300, "spo2" => 100] as $field => $maximum) {
            if (isset($data[$field]) && $data[$field] !== "" &&
                (!filter_var($data[$field], FILTER_VALIDATE_INT) ||
                    (int)$data[$field] < 1 ||
                    (int)$data[$field] > $maximum)) {
                return $this->respondError("Các chỉ số mạch và SpO2 phải nằm trong phạm vi hợp lệ.", 422);
            }
        }
        if (isset($data["weight_at_visit"]) && $data["weight_at_visit"] !== "" &&
            (!is_numeric($data["weight_at_visit"]) ||
                (float)$data["weight_at_visit"] <= 0 ||
                (float)$data["weight_at_visit"] > 999.99)) {
            return $this->respondError("Cân nặng khi khám phải lớn hơn 0 và không vượt quá 999,99 kg.", 422);
        }

        $table = $this->fetchTable("MedicalRecords");
        $connection = $table->getConnection();
        $record = $connection->transactional(function () use ($table, $data, $prescriptionItems, $doctor, $appointmentId) {
            $table->getConnection()->execute(
                "SELECT pg_advisory_xact_lock(3, CAST(:appointment_id AS INTEGER))",
                ["appointment_id" => $appointmentId]
            );
            if ($table->exists(["appointment_id" => $appointmentId])) {
                return null;
            }

            $entity = $table->newEntity([
                "appointment_id" => $appointmentId,
                "doctor_id" => $doctor->id,
                "clinical_notes" => $data["clinical_notes"] ?? null,
                "diagnosis" => trim((string)$data["diagnosis"]),
                "treatment_plan" => $data["treatment_plan"] ?? null,
                "blood_pressure" => $data["blood_pressure"] ?? null,
                "heart_rate" => ($data["heart_rate"] ?? "") !== "" ? (int)$data["heart_rate"] : null,
                "spo2" => ($data["spo2"] ?? "") !== "" ? (int)$data["spo2"] : null,
                "weight_at_visit" => ($data["weight_at_visit"] ?? "") !== "" ? (float)$data["weight_at_visit"] : null,
                "advice_note" => $data["advice_note"] ?? null,
                "follow_up_note" => $data["follow_up_note"] ?? null,
                "is_published" => false,
            ]);
            $table->saveOrFail($entity);

            if ($prescriptionItems !== []) {
                $prescriptionsTable = $this->fetchTable("Prescriptions");
                $prescription = $prescriptionsTable->newEntity([
                    "medical_record_id" => $entity->id,
                    "is_official" => true,
                ]);
                $prescriptionsTable->saveOrFail($prescription);

                $itemsTable = $this->fetchTable("PrescriptionItems");
                foreach ($prescriptionItems as $item) {
                    $prescriptionItem = $itemsTable->newEntity([
                        "prescription_id" => $prescription->id,
                        "medication_id" => $item["medication_id"] ?? null,
                        "medication_name" => trim((string)$item["medication_name"]),
                        "dosage" => $item["dosage"] ?? null,
                        "frequency_per_day" => $item["frequency_per_day"] ?? null,
                        "duration_days" => $item["duration_days"] ?? null,
                        "quantity_mode" => $item["quantity_mode"],
                        "units_per_dose" => $item["units_per_dose"],
                        "total_quantity" => $item["total_quantity"],
                        "instructions" => $item["instructions"] ?? null,
                    ]);
                    $itemsTable->saveOrFail($prescriptionItem);
                }
            }

            return $table->find()
                ->where(["MedicalRecords.id" => $entity->id])
                ->contain(["Prescriptions.PrescriptionItems.Medications"])
                ->firstOrFail();
        });
        if (!$record) {
            return $this->respondError("Lịch khám đã có hồ sơ bệnh án.", 409);
        }

        return $this->respond([
            "medical_record" => $record,
            "prescription_warnings" => array_values(array_unique($prescriptionWarnings)),
        ], 201);
    }

    /** Bác sĩ công bố kết quả cho bệnh nhân xem */
    public function publish($id)
    {
        $this->requireRole(["doctor"]);
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $table = $this->fetchTable("MedicalRecords");
        $record = $table->find()
            ->where(["id" => $id, "doctor_id" => $doctor->id])
            ->firstOrFail();
        $appointment = $this->fetchTable("Appointments")->get($record->appointment_id);
        if ($appointment->status !== "completed") {
            return $this->respondError("Chỉ có thể công bố kết quả sau khi hoàn thành lịch khám.", 422);
        }
        if (!$record->is_published) {
            $record->is_published = true;
            $record->published_at = FrozenTime::now();
            $table->saveOrFail($record);
            (new AppointmentNotificationService())->queueResultReady((int)$record->appointment_id);
            (new InAppNotificationService())->notifyAppointmentPatient(
                (int)$record->appointment_id,
                'result_ready',
                'Kết quả khám đã sẵn sàng',
                'Bác sĩ đã công bố kết quả khám. Bạn có thể xem trong hồ sơ bệnh án.'
            );
        }

        return $this->respond(["message" => "Đã công bố kết quả khám cho bệnh nhân."]);
    }

    private function formatMedicineQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}