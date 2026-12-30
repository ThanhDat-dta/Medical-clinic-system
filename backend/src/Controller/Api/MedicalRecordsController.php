<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;
use Cake\I18n\FrozenDate;
use App\Service\AppointmentNotificationService;
use App\Service\InAppNotificationService;
use RuntimeException;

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
            ->contain([
                'Appointments.Specialties',
                'Encounters.QueueEntries',
                'Doctors.DoctorProfiles',
            ])
            ->leftJoinWith('Appointments')
            ->leftJoinWith('Encounters')
            ->where([
                'OR' => [
                    'Appointments.patient_id' => $patient->id,
                    'Encounters.patient_id' => $patient->id,
                ],
            ])
            ->where(['MedicalRecords.is_published' => true])
            ->order(['MedicalRecords.created_at' => 'DESC'])
            ->all()
            ->toArray();

        foreach ($records as $record) {
            $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, true);
        }

        return $this->respond(['medical_records' => $records]);
    }

    public function view($id)
    {
        $role = $this->currentUserRole();
        if (!in_array($role, ['patient', 'doctor', 'admin'], true)) {
            $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$id, false);
            return $this->respondError('Bạn không có quyền xem hồ sơ bệnh án.', 403);
        }

        $table = $this->fetchTable("MedicalRecords");
        $record = $table->find()
            ->where(['MedicalRecords.id' => $id])
            ->contain([
            "Appointments.Patients", "Appointments.Specialties", "Encounters.Patients",
            "Encounters.QueueEntries", "Doctors.DoctorProfiles",
            "Prescriptions.PrescriptionItems.Medications", "MedicalRecordLabResults",
            ])
            ->first();
        if (!$record) {
            $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$id, false);
            return $this->respondError('Không tìm thấy hồ sơ bệnh án.', 404);
        }

        if ($role === "patient") {
            $patient = $this->fetchTable("Patients")->find()->where(["user_id" => $this->currentUserId()])->first();
            $recordPatientId = $record->appointment?->patient_id ?? $record->encounter?->patient_id;
            if (!$patient || (int)$recordPatientId !== (int)$patient->id) {
                $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, false);
                return $this->respondError('Hồ sơ bệnh án không thuộc bệnh nhân đang đăng nhập.', 403);
            }
            if (!$record->is_published) {
                $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, false);
                return $this->respondError("Kết quả khám chưa được bác sĩ công bố.", 403);
            }
        }
        if ($role === "doctor") {
            $doctor = $this->fetchTable("Doctors")->find()
                ->where(["user_id" => $this->currentUserId()])
                ->first();
            if (!$doctor || (int)$record->doctor_id !== (int)$doctor->id) {
                $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, false);
                return $this->respondError('Hồ sơ bệnh án không thuộc bác sĩ đang đăng nhập.', 403);
            }
        }
        if ($role === 'admin') {
            $patientId = $record->appointment?->patient_id ?? $record->encounter?->patient_id;
            $grant = $patientId === null ? null : $this->fetchTable('AdminClinicalRecordGrants')->find()
                ->where([
                    'admin_user_id' => $this->currentUserId(),
                    'patient_id' => (int)$patientId,
                    'revoked_at IS' => null,
                    'OR' => [
                        'expires_at IS' => null,
                        'expires_at >' => FrozenTime::now(),
                    ],
                ])
                ->first();
            if (!$grant) {
                $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, false);
                return $this->respondError('Quản trị viên chưa được cấp quyền xem hồ sơ của bệnh nhân này.', 403);
            }
        }

        $this->logSensitiveAccess('view_medical_record', 'MedicalRecord', (int)$record->id, true);
        return $this->respond(["medical_record" => $record]);
    }

    /** Bác sĩ tạo hồ sơ bệnh án sau khi khám */
    public function add()
    {
        $this->requireRole(["doctor"]);
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId(), "employment_status" => "active"])->firstOrFail();

        $data = $this->request->getData();
        $appointmentId = filter_var($data["appointment_id"] ?? null, FILTER_VALIDATE_INT);
        $encounterId = filter_var($data["encounter_id"] ?? null, FILTER_VALIDATE_INT);
        if (trim((string)($data["diagnosis"] ?? "")) === ""
            || (!$appointmentId && !$encounterId)
            || ($appointmentId && $encounterId)) {
            return $this->respondError("Cần cung cấp đúng một lịch hẹn hoặc lượt khám cùng chẩn đoán.", 422);
        }

        $appointmentsTable = $this->fetchTable("Appointments");
        $appointment = null;
        if ($encounterId) {
            $encounter = $this->fetchTable("Encounters")->find()
                ->where([
                    'Encounters.id' => $encounterId,
                    'Encounters.doctor_id' => $doctor->id,
                    'Encounters.status' => 'in_progress',
                ])
                ->contain(['CheckIns'])
                ->first();
            if (!$encounter) {
                return $this->respondError("Lượt khám không tồn tại, không thuộc bác sĩ đang đăng nhập hoặc chưa bắt đầu.", 404);
            }
            $appointmentId = $encounter->check_in->appointment_id
                ? (int)$encounter->check_in->appointment_id
                : null;
        } else {
            $appointment = $appointmentsTable->find()
                ->where([
                    "Appointments.id" => $appointmentId,
                    "Appointments.doctor_id" => $doctor->id,
                    "Appointments.status" => "in_progress",
                ])
                ->first();
            if (!$appointment) {
                return $this->respondError("Lịch hẹn không tồn tại, không thuộc bác sĩ đang đăng nhập hoặc chưa được nhận khám.", 404);
            }
            $encounter = $this->fetchTable('Encounters')->find()
                ->where([
                    'Encounters.doctor_id' => $doctor->id,
                    'Encounters.status' => 'in_progress',
                    'Encounters.check_in_id IN' => $this->fetchTable('CheckIns')->find()
                        ->select(['id'])
                        ->where(['appointment_id' => $appointmentId]),
                ])
                ->first();
            if (!$encounter) {
                return $this->respondError("Lịch hẹn chưa được nhận thành một lượt khám.", 409);
            }
            $encounterId = (int)$encounter->id;
        }
        $patientId = $appointment?->patient_id ?? $encounter->patient_id;
        $patient = $this->fetchTable('Patients')->find()
            ->where(['id' => $patientId])
            ->contain(['PatientAllergies'])
            ->firstOrFail();

        $prescriptionItems = $data["prescription_items"] ?? [];
        if (!is_array($prescriptionItems)) {
            return $this->respondError("Danh sách thuốc kê đơn không hợp lệ.", 422);
        }
        $prescriptionWarnings = [];
        $plannedQuantityByMedication = [];
        $allergies = $patient->patient_allergies ?? [];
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
        try {
            $record = $connection->transactional(function () use (
                $table,
                $connection,
                $data,
                $prescriptionItems,
                $doctor,
                $appointmentId,
                $encounterId,
                $patientId
            ) {
                $lockedEncounter = $connection->execute(
                    'SELECT e.doctor_id, e.patient_id, e.status, c.appointment_id
                     FROM encounters e JOIN check_ins c ON c.id = e.check_in_id
                     WHERE e.id = :id FOR UPDATE OF e',
                    ['id' => $encounterId]
                )->fetch('assoc');
                if (!$lockedEncounter
                    || (int)$lockedEncounter['doctor_id'] !== (int)$doctor->id
                    || (int)$lockedEncounter['patient_id'] !== (int)$patientId
                    || $lockedEncounter['status'] !== 'in_progress'
                    || ($lockedEncounter['appointment_id'] === null ? null : (int)$lockedEncounter['appointment_id']) !== $appointmentId
                ) {
                    throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
                }
                $table->getConnection()->execute(
                    "SELECT pg_advisory_xact_lock(6, CAST(:encounter_id AS INTEGER))",
                    ["encounter_id" => $encounterId]
                );
                $hasExistingRecord = $table->exists(["encounter_id" => $encounterId]);
                if (!$hasExistingRecord && $appointmentId !== null) {
                    $hasExistingRecord = $table->exists([
                        "appointment_id" => $appointmentId,
                        "encounter_id IS" => null,
                        "legacy_imported" => true,
                    ]);
                }
                if ($hasExistingRecord) {
                    return null;
                }

                $entity = $table->newEntity([
                    "appointment_id" => $appointmentId,
                    "encounter_id" => $encounterId,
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
                $table->saveOrFail($entity, ['atomic' => false]);

                if ($prescriptionItems !== []) {
                    $prescriptionsTable = $this->fetchTable("Prescriptions");
                    $itemsTable = $this->fetchTable("PrescriptionItems");
                    if ($prescriptionsTable->getConnection() !== $connection || $itemsTable->getConnection() !== $connection) {
                        throw new RuntimeException('DOMAIN_CONNECTION_MISMATCH');
                    }
                    $prescription = $prescriptionsTable->newEntity([
                        "medical_record_id" => $entity->id,
                        "is_official" => true,
                    ]);
                    $prescriptionsTable->saveOrFail($prescription, ['atomic' => false]);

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
                        $itemsTable->saveOrFail($prescriptionItem, ['atomic' => false]);
                    }
                }

                $record = $table->find()
                    ->where(["MedicalRecords.id" => $entity->id])
                    ->contain(["Prescriptions.PrescriptionItems.Medications"])
                    ->firstOrFail();
                $this->logSensitiveAccess('create_medical_record', 'MedicalRecord', (int)$record->id, true, $connection);
                return $record;
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'ENCOUNTER_NOT_ACTIVE') {
                throw $exception;
            }
            return $this->respondError("Lượt khám không còn ở trạng thái đang khám.", 409);
        }
        if (!$record) {
            return $this->respondError("Lượt khám đã có hồ sơ bệnh án.", 409);
        }

        return $this->respond([
            "medical_record" => $record,
            "prescription_warnings" => array_values(array_unique($prescriptionWarnings)),
        ], 201);
    }

    /**
     * Bác sĩ cập nhật hồ sơ bệnh án của encounter đang khám.
     *
     * Chỉ cho phép sửa hồ sơ draft, chưa publish và prescription chưa cấp phát.
     * Không xóa hoặc tạo lại prescription parent.
     */
    public function edit($id)
    {
        $this->requireRole(['doctor']);

        $recordId = filter_var($id, FILTER_VALIDATE_INT);
        if (!$recordId || $recordId < 1) {
            return $this->respondError('ID hồ sơ không hợp lệ.', 422);
        }

        $doctor = $this->fetchTable('Doctors')->find()
            ->where([
                'user_id' => $this->currentUserId(),
                'employment_status' => 'active',
            ])
            ->first();

        if (!$doctor) {
            return $this->respondError('Bác sĩ không hoạt động hoặc không tồn tại.', 403);
        }

        $recordsTable = $this->fetchTable('MedicalRecords');
        $connection = $recordsTable->getConnection();

        // Chỉ lấy tham chiếu để xác định encounter cần khóa.
        $reference = $recordsTable->find()
            ->select(['id', 'encounter_id'])
            ->where([
                'id' => $recordId,
                'doctor_id' => $doctor->id,
            ])
            ->first();

        if (!$reference || $reference->encounter_id === null) {
            return $this->respondError(
                'Không tìm thấy hồ sơ thuộc lượt khám hợp lệ của bác sĩ.',
                404
            );
        }

        $encounterId = (int)$reference->encounter_id;
        $data = $this->request->getData();

        if (
            !array_key_exists('diagnosis', $data)
            || !is_string($data['diagnosis'])
            || trim($data['diagnosis']) === ''
        ) {
            return $this->respondError('Chẩn đoán không hợp lệ.', 422);
        }

        if (mb_strlen($data['diagnosis'], 'UTF-8') > 1000) {
            return $this->respondError('Chẩn đoán vượt quá giới hạn cho phép.', 422);
        }

        foreach (['clinical_notes', 'treatment_plan'] as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return $this->respondError('Dữ liệu hồ sơ không hợp lệ.', 422);
            }
        }

        if (
            isset($data['clinical_notes'])
            && mb_strlen($data['clinical_notes'], 'UTF-8') > 10000
        ) {
            return $this->respondError('Ghi chú lâm sàng quá dài.', 422);
        }

        if (
            isset($data['treatment_plan'])
            && mb_strlen($data['treatment_plan'], 'UTF-8') > 10000
        ) {
            return $this->respondError('Kế hoạch điều trị quá dài.', 422);
        }

        $hasPrescriptionItems = array_key_exists('prescription_items', $data);
        $normalizedItems = [];

        if ($hasPrescriptionItems) {
            if (!is_array($data['prescription_items'])) {
                return $this->respondError('Danh sách thuốc không hợp lệ.', 422);
            }

            $seenItemIds = [];

            foreach ($data['prescription_items'] as $item) {
                if (!is_array($item)) {
                    return $this->respondError('Thông tin thuốc không hợp lệ.', 422);
                }

                $itemId = null;
                if (array_key_exists('id', $item) && $item['id'] !== null && $item['id'] !== '') {
                    $itemId = filter_var($item['id'], FILTER_VALIDATE_INT);

                    if (!$itemId || $itemId < 1 || isset($seenItemIds[$itemId])) {
                        return $this->respondError('ID thuốc không hợp lệ hoặc bị trùng.', 422);
                    }

                    $seenItemIds[$itemId] = true;
                }

                foreach (['frequency_per_day', 'duration_days'] as $field) {
                    if (
                        isset($item[$field])
                        && (
                            !filter_var($item[$field], FILTER_VALIDATE_INT)
                            || (int)$item[$field] < 1
                            || (int)$item[$field] > 32767
                        )
                    ) {
                        return $this->respondError('Tần suất và thời gian sử dụng không hợp lệ.', 422);
                    }
                }

                $quantityMode = (string)($item['quantity_mode'] ?? 'scheduled');

                if (!in_array($quantityMode, ['scheduled', 'manual'], true)) {
                    return $this->respondError('Cách tính số lượng thuốc không hợp lệ.', 422);
                }

                if ($quantityMode === 'scheduled') {
                    if (
                        empty($item['frequency_per_day'])
                        || empty($item['duration_days'])
                        || !is_numeric($item['units_per_dose'] ?? null)
                        || (float)$item['units_per_dose'] <= 0
                        || (float)$item['units_per_dose'] > 1000
                    ) {
                        return $this->respondError('Thông tin liều dùng không hợp lệ.', 422);
                    }

                    $totalQuantity = (float)$item['units_per_dose']
                        * (int)$item['frequency_per_day']
                        * (int)$item['duration_days'];
                } else {
                    if (
                        !is_numeric($item['total_quantity'] ?? null)
                        || (float)$item['total_quantity'] <= 0
                        || (float)$item['total_quantity'] > 999999999.999
                    ) {
                        return $this->respondError('Số lượng thuốc không hợp lệ.', 422);
                    }

                    $totalQuantity = (float)$item['total_quantity'];
                }

                if ($totalQuantity <= 0 || $totalQuantity > 999999999.999) {
                    return $this->respondError('Tổng số lượng thuốc không hợp lệ.', 422);
                }

                $medicationId = filter_var(
                    $item['medication_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$medicationId || $medicationId < 1) {
                    return $this->respondError('Thuốc trong danh mục không hợp lệ.', 422);
                }

                $medication = $this->fetchTable('Medications')->find()
                    ->where([
                        'id' => $medicationId,
                        'is_active' => true,
                        'OR' => [
                            ['expiry_date IS' => null],
                            ['expiry_date >=' => FrozenDate::today()],
                        ],
                    ])
                    ->first();

                if (!$medication) {
                    return $this->respondError(
                        'Thuốc đã hết hạn hoặc không còn trong danh mục.',
                        422
                    );
                }

                if (
                    isset($item['dosage'])
                    && !is_string($item['dosage'])
                ) {
                    return $this->respondError('Liều dùng không hợp lệ.', 422);
                }

                if (
                    isset($item['instructions'])
                    && !is_string($item['instructions'])
                ) {
                    return $this->respondError('Hướng dẫn sử dụng không hợp lệ.', 422);
                }

                $dosage = $item['dosage'] ?? '';

                if (mb_strlen($dosage, 'UTF-8') > 100) {
                    return $this->respondError('Liều dùng không được vượt quá 100 ký tự.', 422);
                }

                $normalizedItems[] = [
                    'id' => $itemId,
                    'medication_id' => (int)$medication->id,
                    'medication_name' => $medication->name,
                    'dosage' => $dosage,
                    'frequency_per_day' => $quantityMode === 'scheduled'
                        ? (int)$item['frequency_per_day']
                        : null,
                    'duration_days' => $quantityMode === 'scheduled'
                        ? (int)$item['duration_days']
                        : null,
                    'quantity_mode' => $quantityMode,
                    'units_per_dose' => $quantityMode === 'scheduled'
                        ? (float)$item['units_per_dose']
                        : 1,
                    'total_quantity' => $totalQuantity,
                    'instructions' => $item['instructions'] ?? null,
                ];
            }
        }

        $prescriptionWarnings = [];

        if ($hasPrescriptionItems) {
            $plannedQuantityByMedication = [];

            foreach ($normalizedItems as $item) {
                $medicationId = $item['medication_id'];

                $plannedQuantityByMedication[$medicationId] =
                    ($plannedQuantityByMedication[$medicationId] ?? 0)
                    + (float)$item['total_quantity'];
            }

            foreach ($plannedQuantityByMedication as $medicationId => $plannedQuantity) {
                $medication = $this->fetchTable('Medications')->get($medicationId);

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
        }

        $prescriptionsTable = $this->fetchTable('Prescriptions');
        $itemsTable = $this->fetchTable('PrescriptionItems');

        if (
            $prescriptionsTable->getConnection() !== $connection
            || $itemsTable->getConnection() !== $connection
        ) {
            throw new RuntimeException('DOMAIN_CONNECTION_MISMATCH');
        }

        try {
            $record = $connection->transactional(function () use (
                $connection,
                $recordsTable,
                $prescriptionsTable,
                $itemsTable,
                $doctor,
                $recordId,
                $encounterId,
                $data,
                $hasPrescriptionItems,
                $normalizedItems
            ) {
                // 1. Khóa encounter trước.
                $lockedEncounter = $connection->execute(
                    'SELECT id, doctor_id, patient_id, status
                    FROM encounters
                    WHERE id = :id
                    FOR UPDATE',
                    ['id' => $encounterId]
                )->fetch('assoc');

                if (
                    !$lockedEncounter
                    || (int)$lockedEncounter['doctor_id'] !== (int)$doctor->id
                    || $lockedEncounter['status'] !== 'in_progress'
                ) {
                    throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
                }

                // Đồng bộ với luồng tạo hồ sơ.
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(6, CAST(:encounter_id AS INTEGER))',
                    ['encounter_id' => $encounterId]
                );

                // 2. Khóa prescription parent trước medical record.
                $lockedPrescriptions = $connection->execute(
                    'SELECT id, dispensing_status
                    FROM prescriptions
                    WHERE medical_record_id = :record_id
                    ORDER BY id
                    FOR UPDATE',
                    ['record_id' => $recordId]
                )->fetchAll('assoc');

                if (count($lockedPrescriptions) > 1) {
                    throw new RuntimeException('MULTIPLE_PRESCRIPTIONS');
                }

                $prescriptionId = null;

                if ($lockedPrescriptions !== []) {
                    $prescription = $lockedPrescriptions[0];

                    if ($prescription['dispensing_status'] !== 'prescribed') {
                        throw new RuntimeException('PRESCRIPTION_NOT_EDITABLE');
                    }

                    $prescriptionId = (int)$prescription['id'];
                }

                // 3. Khóa medical record sau prescription parent.
                $lockedRecord = $connection->execute(
                    'SELECT id, doctor_id, encounter_id, record_status, is_published
                    FROM medical_records
                    WHERE id = :id
                    AND is_published = FALSE
                    FOR UPDATE',
                    ['id' => $recordId]
                )->fetch('assoc');

                if (
                    !$lockedRecord
                    || (int)$lockedRecord['doctor_id'] !== (int)$doctor->id
                    || (int)$lockedRecord['encounter_id'] !== $encounterId
                    || $lockedRecord['record_status'] !== 'draft'
                ) {
                    throw new RuntimeException('RECORD_NOT_EDITABLE');
                }

                // 4. Cập nhật medical record.
                $entity = $recordsTable->get($recordId);
                $entity->diagnosis = trim((string)$data['diagnosis']);
                if (array_key_exists('clinical_notes', $data)) {
                    $entity->clinical_notes = $data['clinical_notes'];
                }

                if (array_key_exists('treatment_plan', $data)) {
                    $entity->treatment_plan = $data['treatment_plan'];
                }

                $recordsTable->saveOrFail($entity, ['atomic' => false]);

                // Không gửi prescription_items nghĩa là không thay đổi thuốc.
                if ($hasPrescriptionItems) {
                    // Chỉ tạo parent khi chưa có và danh sách thuốc không rỗng.
                    if ($prescriptionId === null && $normalizedItems !== []) {
                        $prescription = $prescriptionsTable->newEntity([
                            'medical_record_id' => $recordId,
                            'is_official' => true,
                        ]);

                        $prescriptionsTable->saveOrFail(
                            $prescription,
                            ['atomic' => false]
                        );

                        $prescriptionId = (int)$prescription->id;
                    }

                    if ($prescriptionId !== null) {
                        $existingItems = $itemsTable->find()
                            ->where(['prescription_id' => $prescriptionId])
                            ->all()
                            ->toArray();

                        $existingById = [];
                        foreach ($existingItems as $existingItem) {
                            $existingById[(int)$existingItem->id] = $existingItem;
                        }

                        $retainedIds = [];

                        foreach ($normalizedItems as $itemData) {
                            $itemId = $itemData['id'];
                            unset($itemData['id']);

                            if ($itemId !== null) {
                                if (!isset($existingById[$itemId])) {
                                    throw new RuntimeException('PRESCRIPTION_ITEM_NOT_OWNED');
                                }

                                $itemEntity = $existingById[$itemId];
                                $itemsTable->patchEntity($itemEntity, $itemData);
                            } else {
                                $itemEntity = $itemsTable->newEntity([
                                    'prescription_id' => $prescriptionId,
                                    ...$itemData,
                                ]);
                            }

                            $itemsTable->saveOrFail(
                                $itemEntity,
                                ['atomic' => false]
                            );

                            $retainedIds[(int)$itemEntity->id] = true;
                        }

                        // Xóa các item bị loại khỏi danh sách.
                        foreach ($existingById as $existingId => $existingItem) {
                            if (!isset($retainedIds[$existingId])) {
                                $deleted = $itemsTable->delete(
                                    $existingItem,
                                    ['atomic' => false]
                                );

                                if (!$deleted) {
                                    throw new RuntimeException('PRESCRIPTION_ITEM_DELETE_FAILED');
                                }
                            }
                        }
                    }
                }

                // 5. Audit nằm trong cùng transaction.
                $this->logSensitiveAccess(
                    'update_medical_record',
                    'MedicalRecord',
                    $recordId,
                    true,
                    $connection
                );

                return $recordsTable->find()
                    ->where(['MedicalRecords.id' => $recordId])
                    ->contain(['Prescriptions.PrescriptionItems.Medications'])
                    ->firstOrFail();
            });
        } catch (RuntimeException $exception) {
            $status = match ($exception->getMessage()) {
                'ENCOUNTER_NOT_ACTIVE' => 409,
                'RECORD_NOT_EDITABLE' => 409,
                'PRESCRIPTION_NOT_EDITABLE' => 409,
                'MULTIPLE_PRESCRIPTIONS' => 409,
                'PRESCRIPTION_ITEM_NOT_OWNED' => 422,
                default => null,
            };

            if ($status === null) {
                throw $exception;
            }

            return $this->respondError(
                'Hồ sơ hoặc đơn thuốc không còn ở trạng thái cho phép chỉnh sửa.',
                $status
            );
        }

        return $this->respond([
            'medical_record' => $record,
            'prescription_warnings' => $prescriptionWarnings,
        ]);
    }

    /** Bác sĩ công bố kết quả cho bệnh nhân xem */
    public function publish($id)
    {
        $this->requireRole(["doctor"]);

        $doctor = $this->fetchTable("Doctors")->find()
            ->where([
                "user_id" => $this->currentUserId(),
                "employment_status" => "active",
            ])
            ->firstOrFail();

        $table = $this->fetchTable("MedicalRecords");
        $connection = $table->getConnection();

        // Chỉ lấy thông tin tham chiếu; trạng thái sẽ được kiểm tra lại
        // sau khi khóa các bản ghi bên trong transaction.
        $recordReference = $table->find()
            ->select(['id', 'encounter_id', 'appointment_id'])
            ->where([
                'id' => $id,
                'doctor_id' => $doctor->id,
            ])
            ->firstOrFail();

        $recordId = (int)$recordReference->id;
        $encounterId = $recordReference->encounter_id !== null
            ? (int)$recordReference->encounter_id
            : null;
        $appointmentId = $recordReference->appointment_id !== null
            ? (int)$recordReference->appointment_id
            : null;

        $publishResult = $connection->transactional(function () use (
            $table,
            $connection,
            $doctor,
            $recordId,
            $encounterId,
            $appointmentId
        ): ?array {
            $lockedEncounter = null;

            // Giữ thứ tự khóa encounter -> medical_record.
            if ($encounterId !== null) {
                $lockedEncounter = $connection->execute(
                    'SELECT e.id, e.doctor_id, e.status, c.appointment_id
                    FROM encounters e
                    JOIN check_ins c ON c.id = e.check_in_id
                    WHERE e.id = :id
                    FOR UPDATE OF e',
                    ['id' => $encounterId]
                )->fetch('assoc');

                if (
                    !$lockedEncounter
                    || (int)$lockedEncounter['doctor_id'] !== (int)$doctor->id
                    || $lockedEncounter['status'] !== 'completed'
                ) {
                    return null;
                }
            }

            // Hồ sơ luôn được khóa trước khi cập nhật.
            $lockedRecord = $connection->execute(
                'SELECT id, doctor_id, encounter_id, appointment_id, record_status
                FROM medical_records
                WHERE id = :id
                FOR UPDATE',
                ['id' => $recordId]
            )->fetch('assoc');

            if (
                !$lockedRecord
                || (int)$lockedRecord['doctor_id'] !== (int)$doctor->id
                || ($lockedRecord['encounter_id'] === null ? null : (int)$lockedRecord['encounter_id']) !== $encounterId
                || ($lockedRecord['appointment_id'] === null ? null : (int)$lockedRecord['appointment_id']) !== $appointmentId
                || $lockedRecord['record_status'] !== 'confirmed'
            ) {
                return null;
            }

            if ($lockedEncounter !== null) {
                $encounterAppointmentId = $lockedEncounter['appointment_id'] !== null
                    ? (int)$lockedEncounter['appointment_id']
                    : null;

                if ($encounterAppointmentId !== $appointmentId) {
                    return null;
                }
            } elseif ($appointmentId === null) {
                return null;
            }

            // Khóa appointment sau encounter và medical_record.
            if ($appointmentId !== null) {
                $lockedAppointment = $connection->execute(
                    'SELECT id, doctor_id, status
                    FROM appointments
                    WHERE id = :id
                    FOR UPDATE',
                    ['id' => $appointmentId]
                )->fetch('assoc');

                if (
                    !$lockedAppointment
                    || (int)$lockedAppointment['doctor_id'] !== (int)$doctor->id
                    || $lockedAppointment['status'] !== 'completed'
                ) {
                    return null;
                }
            }

            // Lấy entity mới sau khi đã khóa bản ghi.
            $record = $table->get($recordId);

            if (!$record->is_published) {
                $record->is_published = true;
                $record->published_at = FrozenTime::now();

                $table->saveOrFail($record, ['atomic' => false]);
            }

            $this->logSensitiveAccess(
                'publish_medical_record',
                'MedicalRecord',
                $recordId,
                true,
                $connection
            );

            return [
                'appointment_id' => $appointmentId,
            ];
        });

        if ($publishResult === null) {
            return $this->respondError(
                "Chỉ có thể công bố kết quả sau khi hoàn thành lượt khám.",
                422
            );
        }

        $appointmentId = $publishResult['appointment_id'];

        if ($appointmentId !== null) {
            (new AppointmentNotificationService())->queueResultReady(
                $appointmentId
            );

            $notificationDelivered = (new InAppNotificationService())->notifyAppointmentPatient(
                $appointmentId,
                'result_ready',
                'Kết quả khám đã sẵn sàng',
                'Bác sĩ đã công bố kết quả khám. Bạn có thể xem trong hồ sơ bệnh án.',
                'medical-record:result-ready:' . $recordId
            );

            if (!$notificationDelivered) {
                return $this->respondError(
                    'Hồ sơ đã được công bố nhưng thông báo trong ứng dụng chưa được ghi nhận. Vui lòng thử lại.',
                    503
                );
            }
        }

        return $this->respond([
            "message" => "Đã công bố kết quả khám cho bệnh nhân.",
        ]);
    }

    private function formatMedicineQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}