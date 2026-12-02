<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenDate;
use Cake\I18n\FrozenTime;

/** Danh mục thuốc, phát thuốc và lịch sử nhập/xuất kho. */
class MedicationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $action = $this->request->getParam('action');
        $this->requireRole(
            in_array($action, ['pendingPrescriptions', 'prescriptionHistory', 'dispense', 'cancelPrescription'], true)
                ? ['admin', 'receptionist']
                : ['admin']
        );
    }

    public function index()
    {
        $medications = $this->fetchTable('Medications')->find()
            ->order(['name' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['medications' => $medications]);
    }

    public function add()
    {
        $data = $this->request->getData();
        $error = $this->validateMedication($data, true);
        if ($error !== null) {
            return $this->respondError($error, 422);
        }

        $table = $this->fetchTable('Medications');
        $packageQuantity = $this->positiveDecimal($data['initial_package_quantity'] ?? 0);
        if ($packageQuantity * (float)($data['units_per_package'] ?? 1) > 999999999.999) {
            return $this->respondError('Số lượng sau quy đổi bao bì vượt quá giới hạn.', 422);
        }
        $entity = null;
        try {
            $table->getConnection()->transactional(function () use ($table, $data, $packageQuantity, &$entity): void {
                $entity = $table->newEntity($this->medicationFields($data) + ['stock_quantity' => 0]);
                $table->saveOrFail($entity);
                if ($packageQuantity > 0) {
                    $this->recordReceipt(
                        $entity,
                        $packageQuantity,
                        'Nhập tồn kho ban đầu khi tạo thuốc',
                        'received'
                    );
                }
            });
        } catch (\InvalidArgumentException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $entity = $table->get($entity->id);
        return $this->respond(['medication' => $entity], 201);
    }

    public function edit($id)
    {
        $data = $this->request->getData();
        $error = $this->validateMedication($data, false);
        if ($error !== null) {
            return $this->respondError($error, 422);
        }
        if (array_key_exists('stock_quantity', $data) || array_key_exists('initial_package_quantity', $data)) {
            return $this->respondError('Tồn kho chỉ được thay đổi qua chức năng nhập kho để lưu lịch sử.', 422);
        }

        $table = $this->fetchTable('Medications');
        $entity = $table->get($id);
        $entity = $table->patchEntity($entity, $this->medicationFields($data));
        $table->saveOrFail($entity);

        return $this->respond(['medication' => $entity]);
    }

    public function delete($id)
    {
        $table = $this->fetchTable('Medications');
        $entity = $table->get($id);
        $entity->is_active = false;
        $table->saveOrFail($entity);

        return $this->respond(['message' => 'Đã ẩn thuốc khỏi danh mục.']);
    }

    public function receiveStock($id)
    {
        $data = $this->request->getData();
        $packageQuantity = $this->positiveDecimal($data['package_quantity'] ?? null);
        $reason = trim((string)($data['reason'] ?? ''));
        if ($packageQuantity <= 0 || $packageQuantity > 1000000) {
            return $this->respondError('Số lượng nhập phải lớn hơn 0 và không vượt quá 1.000.000 bao bì.', 422);
        }
        if (mb_strlen($reason) > 500) {
            return $this->respondError('Ghi chú nhập kho không được vượt quá 500 ký tự.', 422);
        }

        $table = $this->fetchTable('Medications');
        $medication = $table->get($id);
        if ($packageQuantity * (float)$medication->units_per_package > 999999999.999) {
            return $this->respondError('Số lượng sau quy đổi bao bì vượt quá giới hạn.', 422);
        }
        try {
            $table->getConnection()->transactional(function () use ($table, $medication, $packageQuantity, $reason): void {
                $this->recordReceipt($medication, $packageQuantity, $reason, 'received');
            });
        } catch (\InvalidArgumentException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        return $this->respond(['medication' => $table->get($id), 'message' => 'Đã nhập kho.']);
    }

    public function stockMovements($id)
    {
        $medication = $this->fetchTable('Medications')->get($id);
        $movements = $this->fetchTable('StockMovements')->find()
            ->where(['StockMovements.medication_id' => $medication->id])
            ->contain([
                'Users' => function ($query) {
                    return $query->select(['Users.id', 'Users.email']);
                },
            ])
            ->order(['StockMovements.created_at' => 'DESC'])
            ->limit(100)
            ->all()
            ->toArray();

        return $this->respond(['movements' => $movements]);
    }

    public function pendingPrescriptions()
    {
        $prescriptions = $this->fetchTable('Prescriptions')->find()
            ->where([
                'Prescriptions.dispensing_status' => 'prescribed',
                'Prescriptions.is_official' => true,
            ])
            ->contain($this->prescriptionContainments())
            ->matching('MedicalRecords', static fn($query) => $query->where(['MedicalRecords.is_published' => true]))
            ->order(['Prescriptions.created_at' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['prescriptions' => array_map([$this, 'dispensingData'], $prescriptions)]);
    }

    public function prescriptionHistory()
    {
        $prescriptions = $this->fetchTable('Prescriptions')->find()
            ->where([
                'Prescriptions.dispensing_status IN' => ['dispensed', 'cancelled'],
                'Prescriptions.is_official' => true,
            ])
            ->contain($this->prescriptionContainments())
            ->matching('MedicalRecords', static fn($query) => $query->where(['MedicalRecords.is_published' => true]))
            ->order(['Prescriptions.created_at' => 'DESC'])
            ->limit(100)
            ->all()
            ->toArray();

        return $this->respond(['prescriptions' => array_map([$this, 'dispensingData'], $prescriptions)]);
    }

    private function dispensingData($prescription): array
    {
        $record = $prescription->medical_record;
        $appointment = $record?->appointment;
        $patient = $appointment?->patient ?? $record?->encounter?->patient;
        if (!$record || !$patient) {
            throw new \RuntimeException('DISPENSING_PATIENT_NOT_FOUND');
        }

        $warnings = [];
        $items = [];
        foreach ($prescription->prescription_items as $item) {
            $medication = $item->medication;
            if ($medication) {
                $names = mb_strtolower(implode(' ', [
                    $medication->name,
                    (string)$medication->generic_name,
                    (string)$medication->description,
                ]));
                foreach ($patient->patient_allergies as $allergy) {
                    $allergen = mb_strtolower(trim((string)$allergy->allergen));
                    if ($allergen !== '' && str_contains($names, $allergen)) {
                        $warnings[] = (string)$medication->name;
                        break;
                    }
                }
            }
            $items[] = [
                'id' => (int)$item->id,
                'medication_id' => $item->medication_id === null ? null : (int)$item->medication_id,
                'medication_name' => (string)$item->medication_name,
                'dosage' => $item->dosage,
                'instructions' => $item->instructions,
                'total_quantity' => $item->total_quantity,
                'medication' => $medication ? [
                    'indication' => $medication->indication,
                    'dispensing_unit' => $medication->dispensing_unit,
                ] : null,
            ];
        }

        return [
            'id' => (int)$prescription->id,
            'created_at' => $prescription->created_at,
            'dispensing_status' => (string)$prescription->dispensing_status,
            'patient_name' => (string)$patient->full_name,
            'doctor_name' => $record->doctor?->doctor_profile?->display_name,
            'specialty_name' => $appointment?->specialty?->name,
            'scheduled_at' => $appointment?->scheduled_at,
            'allergy_warnings' => array_values(array_unique($warnings)),
            'prescription_items' => $items,
        ];
    }

    public function dispense($id)
    {
        $prescriptionsTable = $this->fetchTable('Prescriptions');
        $connection = $prescriptionsTable->getConnection();
        $error = null;
        $prescription = $connection->transactional(function () use ($prescriptionsTable, $connection, $id, &$error) {
            $connection->execute('SELECT id FROM prescriptions WHERE id = :id FOR UPDATE', ['id' => $id]);
            $current = $prescriptionsTable->find()
                ->where(['id' => $id])
                ->contain(['PrescriptionItems.Medications'])
                ->first();
            if (!$current) {
                $error = ['Không tìm thấy đơn thuốc.', 404];
                return null;
            }
            if ($current->dispensing_status !== 'prescribed') {
                $error = ['Đơn thuốc không còn ở trạng thái chờ phát.', 409];
                return null;
            }
            if (!$current->is_official) {
                $error = ['Chỉ có thể phát đơn thuốc chính thức.', 422];
                return null;
            }
            if (!$connection->execute(
                'SELECT id FROM medical_records WHERE id = :id AND is_published IS TRUE FOR SHARE',
                ['id' => $current->medical_record_id]
            )->fetch('assoc')) {
                $error = ['Chỉ có thể phát đơn khi hồ sơ đã được công bố.', 409];
                return null;
            }
            if (empty($current->prescription_items)) {
                $error = ['Đơn thuốc không có thuốc để phát.', 422];
                return null;
            }

            $totals = [];
            foreach ($current->prescription_items as $item) {
                $medicationId = (int)($item->medication_id ?? 0);
                $quantity = $this->positiveDecimal($item->total_quantity ?? null);
                if ($medicationId < 1 || $quantity <= 0) {
                    $error = ['Đơn thuốc có thuốc chưa khai báo đủ số lượng phát. Hãy cập nhật đơn trước khi phát.', 422];
                    return null;
                }
                $totals[$medicationId] = ($totals[$medicationId] ?? 0) + $quantity;
            }
            ksort($totals);

            $medicationsTable = $this->fetchTable('Medications');
            $lockedMedications = [];
            foreach ($totals as $medicationId => $quantity) {
                $connection->execute(
                    'SELECT id FROM medications WHERE id = :id FOR UPDATE',
                    ['id' => $medicationId]
                );
                $medication = $medicationsTable->find()->where(['id' => $medicationId])->first();
                if (!$medication || !$medication->is_active) {
                    $error = ['Một thuốc trong đơn đã ngừng kinh doanh.', 409];
                    return null;
                }
                if ($medication->expiry_date && $medication->expiry_date < FrozenDate::today()) {
                    $error = ['Không thể phát thuốc đã hết hạn: ' . $medication->name . '.', 422];
                    return null;
                }
                if ((float)$medication->stock_quantity < $quantity) {
                    $error = [
                        sprintf(
                            'Không đủ tồn kho thuốc %s (cần %s %s, còn %s %s).',
                            $medication->name,
                            $this->formatQuantity($quantity),
                            $medication->dispensing_unit,
                            $this->formatQuantity((float)$medication->stock_quantity),
                            $medication->dispensing_unit
                        ),
                        409,
                    ];
                    return null;
                }
                $lockedMedications[$medicationId] = $medication;
            }

            $movementsTable = $this->fetchTable('StockMovements');
            foreach ($current->prescription_items as $item) {
                $medication = $lockedMedications[(int)$item->medication_id];
                $quantity = (float)$item->total_quantity;
                $medication->stock_quantity = (float)$medication->stock_quantity - $quantity;
                $medicationsTable->saveOrFail($medication);
                $movementsTable->saveOrFail($movementsTable->newEntity([
                    'medication_id' => $medication->id,
                    'movement_type' => 'dispensed',
                    'quantity_delta' => -$quantity,
                    'prescription_id' => $current->id,
                    'reason' => 'Phát theo đơn thuốc #' . $current->id,
                    'created_by' => $this->currentUserId(),
                ]));
            }

            $current->dispensing_status = 'dispensed';
            $current->dispensed_at = FrozenTime::now();
            $current->dispensed_by = $this->currentUserId();
            $prescriptionsTable->saveOrFail($current);

            return $current;
        });

        if ($error !== null) {
            return $this->respondError($error[0], $error[1]);
        }
        if (!$prescription) {
            return $this->respondError('Không thể phát đơn thuốc.', 500);
        }

        return $this->respond(['prescription' => $prescription, 'message' => 'Đã phát thuốc và cập nhật tồn kho.']);
    }

    public function cancelPrescription($id)
    {
        $confirmReturn = $this->request->getData('confirm_return') === true
            || $this->request->getData('confirm_return') === 'true';
        $prescriptionsTable = $this->fetchTable('Prescriptions');
        $connection = $prescriptionsTable->getConnection();
        $error = null;
        $unpublishedReturn = false;
        $prescription = $connection->transactional(function () use (
            $prescriptionsTable,
            $connection,
            $id,
            $confirmReturn,
            &$error,
            &$unpublishedReturn
        ) {
            $connection->execute('SELECT id FROM prescriptions WHERE id = :id FOR UPDATE', ['id' => $id]);
            $current = $prescriptionsTable->find()
                ->where(['id' => $id])
                ->contain(['PrescriptionItems.Medications'])
                ->first();
            if (!$current) {
                $error = ['Không tìm thấy đơn thuốc.', 404];
                return null;
            }
            $published = $connection->execute(
                'SELECT id FROM medical_records WHERE id = :id AND is_published IS TRUE FOR SHARE',
                ['id' => $current->medical_record_id]
            )->fetch('assoc');
            if (!$published) {
                if ($current->dispensing_status !== 'dispensed' || !$confirmReturn) {
                    $error = ['Không thể hủy đơn chưa được công bố.', 409];
                    return null;
                }
                $unpublishedReturn = true;
            }
            if ($current->dispensing_status === 'cancelled') {
                $error = ['Đơn thuốc đã được hủy trước đó.', 409];
                return null;
            }
            if ($current->dispensing_status === 'dispensed' && !$confirmReturn) {
                $error = ['Chỉ xác nhận hủy sau khi toàn bộ thuốc đã phát được hoàn trả nguyên vẹn về kho.', 422];
                return null;
            }

            if ($current->dispensing_status === 'dispensed') {
                $quantities = [];
                foreach ($current->prescription_items as $item) {
                    $medicationId = (int)($item->medication_id ?? 0);
                    $quantity = $this->positiveDecimal($item->total_quantity ?? null);
                    if ($medicationId < 1 || $quantity <= 0) {
                        $error = ['Không thể hoàn kho vì đơn thuốc thiếu thông tin thuốc hoặc số lượng.', 422];
                        return null;
                    }
                    $quantities[$medicationId] = ($quantities[$medicationId] ?? 0) + $quantity;
                }
                ksort($quantities);
                $medicationsTable = $this->fetchTable('Medications');
                $locked = [];
                foreach ($quantities as $medicationId => $quantity) {
                    $connection->execute(
                        'SELECT id FROM medications WHERE id = :id FOR UPDATE',
                        ['id' => $medicationId]
                    );
                    $medication = $medicationsTable->find()->where(['id' => $medicationId])->first();
                    if (!$medication) {
                        $error = ['Không tìm thấy thuốc cần hoàn kho.', 409];
                        return null;
                    }
                    if ((float)$medication->stock_quantity + $quantity > 999999999.999) {
                        $error = [
                            $unpublishedReturn
                                ? 'Số lượng hoàn kho vượt quá giới hạn tồn kho.'
                                : 'Số lượng hoàn kho vượt quá giới hạn tồn kho của ' . $medication->name . '.',
                            409,
                        ];
                        return null;
                    }
                    $locked[$medicationId] = $medication;
                }

                $movementsTable = $this->fetchTable('StockMovements');
                foreach ($current->prescription_items as $item) {
                    $medication = $locked[(int)$item->medication_id];
                    $quantity = (float)$item->total_quantity;
                    $medication->stock_quantity = (float)$medication->stock_quantity + $quantity;
                    $medicationsTable->saveOrFail($medication);
                    $movementsTable->saveOrFail($movementsTable->newEntity([
                        'medication_id' => $medication->id,
                        'movement_type' => 'returned',
                        'quantity_delta' => $quantity,
                        'prescription_id' => $current->id,
                        'reason' => 'Hoàn kho khi hủy đơn #' . $current->id . ' (đã xác nhận thuốc nguyên vẹn)',
                        'created_by' => $this->currentUserId(),
                    ]));
                }
            }

            $current->dispensing_status = 'cancelled';
            $prescriptionsTable->saveOrFail($current);

            return $current;
        });

        if ($error !== null) {
            return $this->respondError($error[0], $error[1]);
        }
        if (!$prescription) {
            return $this->respondError('Không thể hủy đơn thuốc.', 500);
        }

        if ($unpublishedReturn) {
            return $this->respond(['message' => 'Đã hủy đơn thuốc và ghi nhận hoàn kho.']);
        }
        return $this->respond(['prescription' => $prescription, 'message' => 'Đã hủy đơn thuốc và ghi nhận hoàn kho (nếu có).']);
    }

    private function recordReceipt($medication, float $packageQuantity, string $reason, string $movementType): void
    {
        $medicationsTable = $this->fetchTable('Medications');
        $medicationsTable->getConnection()->execute(
            'SELECT id FROM medications WHERE id = :id FOR UPDATE',
            ['id' => $medication->id]
        );
        $lockedMedication = $medicationsTable->get($medication->id);
        $quantity = $packageQuantity * (float)$lockedMedication->units_per_package;
        if ($quantity <= 0 || (float)$lockedMedication->stock_quantity + $quantity > 999999999.999) {
            throw new \InvalidArgumentException('Số lượng sau quy đổi bao bì không hợp lệ.');
        }

        $lockedMedication->stock_quantity = (float)$lockedMedication->stock_quantity + $quantity;
        $medicationsTable->saveOrFail($lockedMedication);
        $movementsTable = $this->fetchTable('StockMovements');
        $movementsTable->saveOrFail($movementsTable->newEntity([
            'medication_id' => $lockedMedication->id,
            'movement_type' => $movementType,
            'quantity_delta' => $quantity,
            'package_quantity' => $packageQuantity,
            'package_name' => $lockedMedication->package_name,
            'reason' => $reason !== '' ? $reason : 'Nhập kho',
            'created_by' => $this->currentUserId(),
        ]));
    }

    private function validateMedication(array $data, bool $isCreate): ?string
    {
        $name = trim((string)($data['name'] ?? ''));
        if (($isCreate || array_key_exists('name', $data)) && ($name === '' || mb_strlen($name) > 255)) {
            return 'Tên thuốc là bắt buộc và tối đa 255 ký tự.';
        }
        foreach (['dispensing_unit', 'package_name'] as $requiredField) {
            if (($isCreate || array_key_exists($requiredField, $data))
                && trim((string)($data[$requiredField] ?? '')) === '') {
                return 'Cần khai báo đơn vị xuất nhỏ nhất và tên bao bì nhập kho.';
            }
        }
        foreach ([
            'generic_name' => 255,
            'category' => 50,
            'dispensing_unit' => 40,
            'package_name' => 40,
        ] as $field => $maxLength) {
            if (isset($data[$field]) && mb_strlen(trim((string)$data[$field])) > $maxLength) {
                return 'Thông tin đơn vị hoặc phân loại thuốc vượt quá độ dài cho phép.';
            }
        }
        foreach (['description', 'indication', 'contraindications', 'common_side_effects'] as $field) {
            if (isset($data[$field]) && mb_strlen((string)$data[$field]) > 5000) {
                return 'Mô tả thuốc không được vượt quá 5.000 ký tự.';
            }
        }
        if (array_key_exists('units_per_package', $data)
            && ($this->positiveDecimal($data['units_per_package']) <= 0 || $this->positiveDecimal($data['units_per_package']) > 1000000)) {
            return 'Số đơn vị trong mỗi bao bì phải lớn hơn 0 và không vượt quá 1.000.000.';
        }
        if (array_key_exists('initial_package_quantity', $data)
            && (!is_numeric($data['initial_package_quantity'])
                || !is_finite((float)$data['initial_package_quantity'])
                || (float)$data['initial_package_quantity'] < 0
                || (float)$data['initial_package_quantity'] > 1000000)) {
            return 'Số bao bì nhập ban đầu không hợp lệ.';
        }
        foreach (['unit_price', 'low_stock_threshold'] as $field) {
            if (array_key_exists($field, $data) && (!is_numeric($data[$field]) || (float)$data[$field] < 0)) {
                return 'Giá và ngưỡng tồn kho phải là số không âm.';
            }
        }
        if (isset($data['expiry_date']) && $data['expiry_date'] !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$data['expiry_date']);
            if (!$date || $date->format('Y-m-d') !== $data['expiry_date']) {
                return 'Hạn dùng không hợp lệ.';
            }
        }

        return null;
    }

    private function medicationFields(array $data): array
    {
        $allowed = [
            'name', 'generic_name', 'category', 'description', 'unit_price',
            'expiry_date', 'low_stock_threshold', 'dispensing_unit',
            'package_name', 'units_per_package', 'indication',
            'contraindications', 'common_side_effects',
        ];
        $fields = array_intersect_key($data, array_flip($allowed));
        foreach (['name', 'generic_name', 'category', 'dispensing_unit', 'package_name'] as $field) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = trim((string)$fields[$field]) ?: null;
            }
        }
        foreach (['unit_price', 'low_stock_threshold', 'units_per_package'] as $field) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = (float)$fields[$field];
            }
        }
        if (array_key_exists('expiry_date', $fields) && $fields['expiry_date'] === '') {
            $fields['expiry_date'] = null;
        }
        if ($fields !== []) {
            $fields['updated_at'] = FrozenTime::now();
        }

        return $fields;
    }

    private function positiveDecimal($value): float
    {
        return is_numeric($value) && is_finite((float)$value) ? (float)$value : 0.0;
    }

    private function formatQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
    
    private function prescriptionContainments(): array
    {
        $contain = [
            'PrescriptionItems.Medications',
            'MedicalRecords.Doctors.DoctorProfiles',
            'MedicalRecords.Appointments.Patients.PatientAllergies',
            'MedicalRecords.Appointments.Specialties',
        ];

        $connection = $this->fetchTable('MedicalRecords')->getConnection();
        $tables = $connection->getSchemaCollection()->listTables();

        if (in_array('encounters', $tables, true)) {
            $contain[] = 'MedicalRecords.Encounters.Patients.PatientAllergies';
        }

        return $contain;
    }
}