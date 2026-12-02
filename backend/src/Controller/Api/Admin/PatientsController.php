<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use App\Service\ClinicOperationsService;
use App\Service\ClinicOperationsGateway;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\PatientSearchService;
use Cake\Database\Exception\QueryException;
use Cake\Event\EventInterface;
use DateTimeImmutable;

class PatientsController extends AppController
{
    protected function createClinicOperationsService(): ClinicOperationsGateway
    {
        return new ClinicOperationsService();
    }

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'receptionist']);
    }

    public function index()
    {
        if ($this->currentUserRole() !== 'admin') {
            return $this->respondError('Receptionist cần sử dụng POST search để tra cứu bệnh nhân.', 403);
        }
        try {
            $result = (new PatientSearchService())->searchAdminLegacy($this->request->getQueryParams());
        } catch (\RuntimeException $exception) {
            $errors = [
                'INVALID_PATIENT_PAGINATION' => ['Thông tin phân trang không hợp lệ.', 422],
                'INVALID_PATIENT_SEARCH' => ['Từ khóa tìm kiếm không hợp lệ hoặc vượt quá 100 ký tự.', 422],
                'INVALID_PATIENT_GENDER' => ['Bộ lọc giới tính không hợp lệ.', 422],
                'INVALID_PATIENT_STATUS' => ['Bộ lọc trạng thái tài khoản không hợp lệ.', 422],
            ];
            if (!isset($errors[$exception->getMessage()])) {
                throw $exception;
            }
            [$message, $status] = $errors[$exception->getMessage()];
            return $this->respondError($message, $status);
        }

        $this->logSensitiveAccess('view_patient_directory', 'Patient', null, true);

        return $this->respond([
            'patients' => array_map([self::class, 'serializePatient'], $result['patients']),
            'pagination' => $result['pagination'],
        ]);
    }

    public function search()
    {
        if ($this->currentUserRole() !== 'receptionist') {
            return $this->respondError('Chỉ Receptionist được sử dụng POST patient search.', 403);
        }
        try {
            $result = (new PatientSearchService())->searchReceptionist(
                (array)$this->request->getData(),
                $this->currentUserId()
            );
        } catch (\RuntimeException $exception) {
            $errors = [
                'INVALID_PATIENT_SEARCH' => ['Thông tin tìm kiếm không hợp lệ.', 422],
                'INVALID_PATIENT_PAGINATION' => ['Thông tin phân trang không hợp lệ.', 422],
                'INVALID_PATIENT_GENDER' => ['Bộ lọc giới tính không hợp lệ.', 422],
                'INVALID_REVIEW_CRITERIA' => ['Tiêu chí rà soát không hợp lệ.', 422],
                'REVIEW_CANDIDATE_SET_TOO_LARGE' => ['Có quá nhiều hồ sơ để xác nhận một lần. Hãy thu hẹp tiêu chí tìm kiếm.', 422],
                'UNICODE_NORMALIZATION_UNAVAILABLE' => ['Dịch vụ chuẩn hóa tên hiện không khả dụng.', 503],
            ];
            if (!isset($errors[$exception->getMessage()])) {
                throw $exception;
            }
            (new AuditLogger())->log(
                $this->currentUserId(),
                'search_patient_directory',
                'Patient',
                null,
                [
                    'request_id' => (string)$this->request->getAttribute('request_id'),
                    'outcome' => 'validation_failed',
                ],
                $this->request->clientIp()
            );
            [$message, $status] = $errors[$exception->getMessage()];
            return $this->respondError($message, $status);
        }

        (new AuditLogger())->log(
            $this->currentUserId(),
            'search_patient_directory',
            'Patient',
            null,
            [
                'request_id' => (string)$this->request->getAttribute('request_id'),
                'page' => $result['pagination']['page'],
                'limit' => $result['pagination']['limit'],
                'result_count' => count($result['patients']),
                'total' => $result['pagination']['total'],
                'outcome' => 'success',
            ],
            $this->request->clientIp()
        );
        $this->response = $this->response->withHeader('Cache-Control', 'no-store');

        return $this->respond($result);
    }

    public function add()
    {
        $isReceptionist = $this->currentUserRole() === 'receptionist';
        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        try {
            $service = $this->createClinicOperationsService();
            $result = $isReceptionist
                ? $service->createReceptionPatient(
                    (array)$this->request->getData(),
                    $this->currentUserId(),
                    $key,
                    $this->request->clientIp(),
                    (string)$this->request->getAttribute('request_id')
                )
                : $service->createPatient(
                    $this->request->getData(),
                    $this->currentUserId(),
                    $key,
                    $this->request->clientIp(),
                    (string)$this->request->getAttribute('request_id')
                );
        } catch (\RuntimeException $exception) {
            if ($exception instanceof ClinicTransactionOutcomeException
                && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                    || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
            ) {
                return $this->respondTransactionOutcome($exception);
            }
            $errors = [
                'IDEMPOTENCY_KEY_REQUIRED' => ['Thiếu hoặc sai khóa Idempotency-Key.', 422],
                'IDEMPOTENCY_KEY_REUSED' => ['Khóa Idempotency-Key đã được dùng cho yêu cầu khác.', 409],
                'LEGACY_IDEMPOTENCY_UNVERIFIABLE' => ['Không thể xác minh an toàn yêu cầu cũ.', 409],
                'INVALID_RECEPTION_PATIENT_DATA' => ['Dữ liệu hồ sơ không hợp lệ.', 422],
                'INVALID_PATIENT_NAME' => ['Họ tên là bắt buộc và không quá 150 ký tự.', 422],
                'INVALID_PATIENT_DOB' => ['Ngày sinh không hợp lệ.', 422],
                'INVALID_PATIENT_GENDER' => ['Giới tính không hợp lệ.', 422],
                'INVALID_PATIENT_PHONE' => ['Số điện thoại không hợp lệ.', 422],
                'INVALID_PATIENT_EMAIL' => ['Email không hợp lệ.', 422],
                'INVALID_PATIENT_ADDRESS' => ['Địa chỉ không được vượt quá 255 ký tự.', 422],
                'INVALID_REVIEW_CRITERIA' => ['Tiêu chí rà soát không hợp lệ.', 422],
                'IDENTITY_REVIEW_REQUIRED' => ['Cần tìm kiếm và rà soát hồ sơ trước khi tạo.', 422],
                'IDENTITY_ATTESTATION_REQUIRED' => ['Cần xác nhận đã kiểm tra danh tính bệnh nhân và người đại diện.', 422],
                'REVIEW_CRITERIA_MISMATCH' => ['Thông tin tạo hồ sơ khác với tiêu chí đã rà soát. Hãy tìm kiếm lại.', 409],
                'INVALID_REVIEW_TOKEN' => ['Phiên rà soát không hợp lệ hoặc đã hết hạn. Hãy tìm kiếm lại.', 422],
                'DUPLICATE_REVIEW_REQUIRED' => ['Danh sách ứng viên đã thay đổi hoặc chưa được rà soát đầy đủ. Hãy tìm kiếm và rà soát lại.', 409],
                'REVIEW_CANDIDATE_SET_TOO_LARGE' => ['Có quá nhiều hồ sơ để xác nhận một lần. Hãy thu hẹp tiêu chí tìm kiếm.', 422],
                'UNICODE_NORMALIZATION_UNAVAILABLE' => ['Dịch vụ chuẩn hóa tên hiện không khả dụng.', 503],
                'REVIEW_TOKEN_CONFIGURATION_ERROR' => ['Dịch vụ rà soát danh tính hiện không khả dụng.', 503],
            ];
            if (!isset($errors[$exception->getMessage()])) {
                throw $exception;
            }
            if ($isReceptionist && in_array($exception->getMessage(), [
                'REVIEW_CRITERIA_MISMATCH',
                'INVALID_REVIEW_TOKEN',
                'DUPLICATE_REVIEW_REQUIRED',
                'IDENTITY_ATTESTATION_REQUIRED',
            ], true)) {
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'create_patient_review_rejected',
                    'Patient',
                    null,
                    [
                        'request_id' => (string)$this->request->getAttribute('request_id'),
                        'outcome' => 'review_required',
                        'reason_code' => $exception->getMessage(),
                    ],
                    $this->request->clientIp()
                );
            }
            [$message, $status] = $errors[$exception->getMessage()];
            return $this->respondError($message, $status);
        }

        $patientQuery = $this->fetchTable('Patients')->find()
            ->where(['Patients.id' => (int)$result['id']]);
        if ($isReceptionist) {
            $patientQuery->select([
                'Patients.id', 'Patients.user_id', 'Patients.patient_code', 'Patients.full_name',
                'Patients.date_of_birth', 'Patients.gender', 'Patients.address',
                'Patients.contact_phone', 'Patients.contact_email',
            ])->contain([
                'Users' => function ($query) {
                    return $query->select(['Users.id', 'Users.phone', 'Users.email']);
                },
            ]);
        } else {
            $patientQuery->contain(['Users']);
        }
        $patient = $patientQuery->firstOrFail();
        $this->logSensitiveAccess('view_patient_profile', 'Patient', (int)$patient->id, true);

        return $this->respond([
            'patient' => $isReceptionist
                ? self::serializeReceptionPatient($patient)
                : self::serializePatient($patient),
            'possible_duplicates' => $result['possible_duplicates'] ?? [],
            'warning_snapshot_available' => $result['warning_snapshot_available'] ?? false,
        ], $result['replayed'] ? 200 : 201);
    }

    public function view($id)
    {
        $isReceptionist = $this->currentUserRole() === 'receptionist';
        $userFields = ['Users.id', 'Users.email', 'Users.phone'];
        if (!$isReceptionist) {
            $userFields[] = 'Users.is_active';
        }
        $contain = [
            'Users' => function ($query) use ($userFields) {
                return $query->select($userFields);
            },
        ];
        if (!$isReceptionist) {
            $contain[] = 'EmergencyContacts';
        }
        $patient = $this->fetchTable('Patients')->find()
            ->where(['Patients.id' => $id])
            ->contain($contain)
            ->first();
        if (!$patient) {
            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân.', 404);
        }

        $this->logSensitiveAccess('view_patient_profile', 'Patient', (int)$patient->id, true);

        $patientData = $isReceptionist
            ? self::serializeReceptionPatient($patient)
            : self::serializePatient($patient, true);

        return $this->respond(['patient' => $patientData]);
    }

    public function edit($id)
    {
        $patientsTable = $this->fetchTable('Patients');
        $patient = $patientsTable->find()->where(['id' => $id])->first();
        if (!$patient) {
            return $this->respondError('Không tìm thấy hồ sơ bệnh nhân.', 404);
        }

        $data = $this->request->getData();
        $isReceptionist = $this->currentUserRole() === 'receptionist';
        $receptionistFields = [
            'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email',
        ];
        if ($isReceptionist && array_diff(array_keys($data), $receptionistFields) !== []) {
            return $this->respondError('Có trường dữ liệu không được phép cập nhật.', 422);
        }
        $allowedPatientFields = $isReceptionist
            ? $receptionistFields
            : ['full_name', 'date_of_birth', 'gender', 'address'];
        $patientFields = array_intersect_key($data, array_flip($allowedPatientFields));
        if ($isReceptionist && $patientFields === []) {
            return $this->respondError('Cần cung cấp ít nhất một trường được phép cập nhật.', 422);
        }

        if ($isReceptionist) {
            foreach ($patientFields as $field => $value) {
                if ($value !== null && !is_string($value)) {
                    return $this->respondError('Giá trị trường cập nhật không hợp lệ.', 422);
                }
                $patientFields[$field] = $value === null ? null : trim($value);
            }
        }
        if (array_key_exists('full_name', $patientFields)) {
            if (!is_string($patientFields['full_name'])) {
                return $this->respondError('Họ tên không hợp lệ.', 422);
            }
            $patientFields['full_name'] = trim($patientFields['full_name']);
            if ($patientFields['full_name'] === '' || mb_strlen($patientFields['full_name']) > 150) {
                return $this->respondError('Họ tên là bắt buộc và không quá 150 ký tự.', 422);
            }
        }
        if (array_key_exists('date_of_birth', $patientFields) && $patientFields['date_of_birth'] !== null && $patientFields['date_of_birth'] !== '') {
            if (!is_string($patientFields['date_of_birth'])) {
                return $this->respondError('Ngày sinh không hợp lệ.', 422);
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$patientFields['date_of_birth']);
            if (!$date || $date->format('Y-m-d') !== $patientFields['date_of_birth'] || $date > new DateTimeImmutable('today')) {
                return $this->respondError('Ngày sinh không hợp lệ.', 422);
            }
        }
        if (array_key_exists('gender', $patientFields)) {
            if ($patientFields['gender'] === '') {
                $patientFields['gender'] = null;
            } elseif ($patientFields['gender'] !== null
                && !in_array($patientFields['gender'], ['male', 'female', 'other'], true)) {
                return $this->respondError('Giới tính không hợp lệ.', 422);
            }
        }
        if (array_key_exists('address', $patientFields)) {
            if ($patientFields['address'] !== null && !is_string($patientFields['address'])) {
                return $this->respondError('Địa chỉ không hợp lệ.', 422);
            }
            $patientFields['address'] = $patientFields['address'] === null
                ? null
                : trim($patientFields['address']);
            if (!$isReceptionist && $patientFields['address'] === null) {
                $patientFields['address'] = '';
            }
            if (mb_strlen((string)$patientFields['address']) > 255) {
                return $this->respondError('Địa chỉ không được vượt quá 255 ký tự.', 422);
            }
        }
        if ($isReceptionist && array_key_exists('contact_phone', $patientFields)) {
            $phone = $patientFields['contact_phone'];
            if ($phone !== null && $phone !== ''
                && !preg_match('/^\+?[0-9][0-9 ()-]{6,19}$/', $phone)) {
                return $this->respondError('Số điện thoại liên hệ không hợp lệ.', 422);
            }
            $patientFields['contact_phone'] = $phone === '' ? null : $phone;
        }
        if ($isReceptionist && array_key_exists('contact_email', $patientFields)) {
            $email = $patientFields['contact_email'];
            if ($email !== null && $email !== '') {
                $email = mb_strtolower($email);
                if (mb_strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $this->respondError('Email liên hệ không hợp lệ.', 422);
                }
            }
            $patientFields['contact_email'] = $email === '' ? null : $email;
        }
        if (array_key_exists('date_of_birth', $patientFields) && $patientFields['date_of_birth'] === '') {
            $patientFields['date_of_birth'] = null;
        }

        $phone = null;
        if (array_key_exists('phone', $data)) {
            if ($isReceptionist) {
                return $this->respondError('Có trường dữ liệu không được phép cập nhật.', 422);
            }
            if ($data['phone'] !== null && !is_string($data['phone'])) {
                return $this->respondError('Số điện thoại không hợp lệ.', 422);
            }
            $phone = trim((string)$data['phone']);
            if ($phone !== '' && !preg_match('/^0[0-9]{9,10}$/', $phone)) {
                return $this->respondError('Số điện thoại không hợp lệ.', 422);
            }
            $usersTable = $this->fetchTable('Users');
            if ($phone !== '' && $usersTable->exists([
                'phone' => $phone,
                'id !=' => $patient->user_id,
            ])) {
                return $this->respondError('Số điện thoại đã được sử dụng.', 409);
            }
        }
        if ($patientFields === [] && $phone === null) {
            return $this->respondError('Cần cung cấp ít nhất một trường để cập nhật.', 422);
        }

        $connection = $patientsTable->getConnection();
        try {
            $connection->transactional(function () use ($patientsTable, $patient, $patientFields, $phone, $data): void {
                if ($patientFields !== []) {
                    $patientsTable->patchEntity($patient, $patientFields);
                    $patientsTable->saveOrFail($patient);
                }
                if (array_key_exists('phone', $data)) {
                    $user = $this->fetchTable('Users')->get($patient->user_id);
                    $user->phone = $phone === '' ? null : $phone;
                    $this->fetchTable('Users')->saveOrFail($user);
                }
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'update_patient_profile',
                    'Patient',
                    (int)$patient->id,
                    ['changed_fields' => array_values(array_unique([
                        ...array_keys($patientFields),
                        ...(array_key_exists('phone', $data) ? ['phone'] : []),
                    ])), 'request_id' => (string)$this->request->getAttribute('request_id'), 'outcome' => 'success'],
                    $this->request->clientIp()
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Thông tin email hoặc số điện thoại đã được sử dụng.', 409);
        }

        $updatedPatient = $patientsTable->find()
            ->where(['Patients.id' => $patient->id])
            ->contain([
                'Users' => function ($query) {
                    return $query->select(['Users.id', 'Users.email', 'Users.phone', 'Users.is_active']);
                },
            ])
            ->firstOrFail();

        $updatedData = $isReceptionist
            ? self::serializeReceptionPatient($updatedPatient)
            : self::serializePatient($updatedPatient);

        return $this->respond(['patient' => $updatedData]);
    }

    private static function serializeReceptionPatient($patient): array
    {
        $user = $patient->user ?? null;

        return [
            'id' => (int)$patient->id,
            'patient_code' => $patient->patient_code,
            'full_name' => $patient->full_name,
            'date_of_birth' => $patient->date_of_birth,
            'gender' => $patient->gender,
            'address' => $patient->address,
            'contact_phone' => $patient->contact_phone,
            'contact_email' => $patient->contact_email,
            'user' => [
                'phone' => $user?->phone,
                'email' => $user?->email,
                'has_account' => $user !== null,
            ],
        ];
    }

    private static function serializePatient($patient, bool $includeContacts = false): array
    {
        $data = [
            'id' => (int)$patient->id,
            'patient_code' => $patient->patient_code,
            'full_name' => $patient->full_name,
            'date_of_birth' => $patient->date_of_birth,
            'gender' => $patient->gender,
            'address' => $patient->address,
            'avatar' => $patient->avatar,
            'status' => $patient->user && !$patient->user->is_active ? 'inactive' : 'active',
            'created_at' => $patient->created_at,
            'user' => [
                'email' => $patient->user?->email,
                'phone' => $patient->user?->phone,
            ],
        ];
        if ($includeContacts) {
            $data['emergency_contacts'] = array_map(static function ($contact): array {
                return [
                    'id' => (int)$contact->id,
                    'name' => $contact->name,
                    'relationship' => $contact->relationship,
                    'phone' => $contact->phone,
                ];
            }, $patient->emergency_contacts ?? []);
        }

        return $data;
    }
}
