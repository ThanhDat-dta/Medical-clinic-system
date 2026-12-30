<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\DoctorEmploymentLock;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Database\Exception\QueryException;
use App\Service\DoctorResponseSerializer;
use App\Service\EmailVerificationService;
use Cake\Log\Log;

/**
 * Đánh dấu unique conflict phát sinh trong lúc tạo tài khoản User.
 */
final class DoctorAccountConflictException extends \RuntimeException
{
}

final class DoctorLicenseConflictException extends \RuntimeException
{
}

/**
 * Admin CRUD cho bác sĩ. Tài khoản bác sĩ chỉ được tạo bởi admin (không tự đăng ký).
 */
class DoctorsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["admin"]);
    }

    public function index()
    {
        $doctors = $this->fetchTable("Doctors")->find()
            ->contain(["Users", "Specialties", "DoctorProfiles"])
            ->all()->toArray();

        $this->attachStats($doctors);

        $serializer = new DoctorResponseSerializer();
        $doctors = array_map(
            fn ($doctor): array => $serializer->serializeAdminDoctorListItem($doctor),
            $doctors
        );

        return $this->respond(["doctors" => $doctors]);
    }

    public function view($id)
    {
        $doctor = $this->fetchTable("Doctors")->get($id, contain: [
            "Users", "Specialties", "DoctorProfiles",
            "DoctorQualifications", "DoctorExperiences", "DoctorSchedules",
        ]);

        $doctors = [$doctor];
        $this->attachStats($doctors);

        $serializer = new DoctorResponseSerializer();

        return $this->respond([
            "doctor" => $serializer->serializeAdminDoctorDetail($doctors[0]),
        ]);
    }

    public function add()
    {
        $data = $this->request->getData();

        $data["display_name"] = trim((string)($data["display_name"] ?? ""));
        $data["license_number"] = trim((string)($data["license_number"] ?? ""));
        $data["email"] = strtolower(trim((string)($data["email"] ?? "")));
        $data["phone"] = trim((string)($data["phone"] ?? ""));
        $temporaryPassword = (string)($data["temporary_password"] ?? "");

        if (
            $data["display_name"] === ""
            || mb_strlen($data["display_name"]) > 150
        ) {
            return $this->respondError(
                "Tên hiển thị không được để trống và tối đa 150 ký tự.",
                422
            );
        }

        if (
            $data["license_number"] === ""
            || mb_strlen($data["license_number"]) > 100
        ) {
            return $this->respondError(
                "Số chứng chỉ hành nghề không được để trống và tối đa 100 ký tự.",
                422
            );
        }

        if (strlen($temporaryPassword) < 8) {
            return $this->respondError("Mật khẩu tạm phải có ít nhất 8 ký tự.", 422);
        }

        if (
            $data["email"] === ""
            || filter_var($data["email"], FILTER_VALIDATE_EMAIL) === false
        ) {
            return $this->respondError("Vui lòng cung cấp địa chỉ email hợp lệ cho bác sĩ.", 422);
        }

        if (
            $data["phone"] !== ""
            && preg_match('/^0[0-9]{9,10}$/D', $data["phone"]) !== 1
        ) {
            return $this->respondError(
                "Số điện thoại phải gồm 10 hoặc 11 chữ số và bắt đầu bằng 0.",
                422
            );
        }

        $specialtyId = filter_var(
            (string)($data["primary_specialty_id"] ?? ""),
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 1]]
        );

        if ($specialtyId === false) {
            return $this->respondError("Vui lòng chọn chuyên khoa hợp lệ.", 422);
        }

        $specialtiesTable = $this->fetchTable("Specialties");

        if (!$specialtiesTable->exists(["id" => $specialtyId])) {
            return $this->respondError("Chuyên khoa không tồn tại.", 422);
        }

        $yearsRaw = $data["years_of_experience"] ?? 0;
        if (
            !(is_int($yearsRaw) || (is_string($yearsRaw) && ctype_digit($yearsRaw)))
            || (int)$yearsRaw > 32767
        ) {
            return $this->respondError(
                "Số năm kinh nghiệm phải là số nguyên từ 0 đến 32767.",
                422
            );
        }

        $feeRaw = (string)($data["consultation_fee"] ?? "300000");
        if (preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $feeRaw) !== 1) {
            return $this->respondError(
                "Phí khám phải là số không âm, tối đa 10 chữ số phần nguyên và 2 chữ số thập phân.",
                422
            );
        }

        $data["phone"] = $data["phone"] !== "" ? $data["phone"] : null;
        $data["primary_specialty_id"] = (int)$specialtyId;
        $data["years_of_experience"] = (int)$yearsRaw;
        $data["consultation_fee"] = $feeRaw;

        $usersTable = $this->fetchTable("Users");
        $doctorsTable = $this->fetchTable("Doctors");
        $profilesTable = $this->fetchTable("DoctorProfiles");
        if (
            !empty($data["email"])
            && $usersTable->exists(["email" => $data["email"]])
        ) {
            return $this->respondError("Email đã được sử dụng.", 409);
        }
        $connection = $usersTable->getConnection();

        if (
            $doctorsTable->getConnection() !== $connection
            || $profilesTable->getConnection() !== $connection
        ) {
            throw new \LogicException('DOCTOR_CREATE_CONNECTION_MISMATCH');
        }

        $actorId = $this->currentUserId();
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);

        try {
            $doctor = $connection->transactional(function () use (
                $data,
                $temporaryPassword,
                $usersTable,
                $doctorsTable,
                $profilesTable,
                $connection,
                $audit,
                $actorId
            ) {
                $user = $usersTable->newEntity([
                    "email" => $data["email"] ?? null,
                    "phone" => $data["phone"] ?? null,
                    "password_hash" => password_hash($temporaryPassword, PASSWORD_BCRYPT),
                    "role" => "doctor",
                    "is_active" => true,
                ]);
                try {
                    $usersTable->saveOrFail($user);
                } catch (QueryException $exception) {
                    if ((string)$exception->getCode() !== '23505') {
                        throw $exception;
                    }

                    throw new DoctorAccountConflictException(
                        'DOCTOR_ACCOUNT_UNIQUE_CONFLICT',
                        0,
                        $exception
                    );
                }

                $doctor = $doctorsTable->newEntity([
                    "user_id" => $user->id,
                    "license_number" => $data["license_number"],
                    "primary_specialty_id" => $data["primary_specialty_id"],
                    "employment_status" => "active",
                ]);
                try {
                    $doctorsTable->saveOrFail($doctor);
                } catch (QueryException $exception) {
                    if (
                        (string)$exception->getCode() === '23505'
                        && $this->isConstraintViolation(
                            $exception,
                            'doctors_license_number_key'
                        )
                    ) {
                        throw new DoctorLicenseConflictException(
                            'DOCTOR_LICENSE_UNIQUE_CONFLICT',
                            0,
                            $exception
                        );
                    }

                    throw $exception;
                }

                $profile = $profilesTable->newEntity([
                    "doctor_id" => $doctor->id,
                    "display_name" => $data["display_name"],
                    "biography" => $data["biography"] ?? null,
                    "years_of_experience" => $data["years_of_experience"] ?? 0,
                    "consultation_fee" => $data["consultation_fee"] ?? 300000,
                    "hospital_name" => $data["hospital_name"] ?? null,
                    "specialty_tags" => $data["specialty_tags"] ?? null,
                    "default_room" => $data["default_room"] ?? null,
                ]);
                $profilesTable->saveOrFail($profile);

                $audit->log(
                    $connection,
                    $actorId,
                    'create_doctor',
                    'Doctor',
                    (int)$doctor->id,
                    ['display_name' => $data['display_name']],
                    null
                );

                return $doctor;
            });
        } catch (DoctorAccountConflictException) {
            return $this->respondError(
                "Email hoặc số điện thoại đã được sử dụng.",
                409
            );
        } catch (DoctorLicenseConflictException) {
            return $this->respondError(
                "Số chứng chỉ hành nghề đã được sử dụng.",
                409
            );
        }

        if (!empty($data["email"])) {
            try {
                $this->issueEmailVerification(
                    (int)$doctor->user_id,
                    $data["email"]
                );
            } catch (\Throwable $exception) {
                Log::error(
                    'Không thể enqueue email xác thực cho tài khoản bác sĩ.',
                    [
                        'exception_class' => get_class($exception),
                        'exception_code' => $exception->getCode(),
                    ]
                );

                return $this->respondError(
                    "Tài khoản bác sĩ đã được tạo nhưng chưa gửi được email xác thực. "
                    . "Tài khoản vẫn chưa được xác thực.",
                    503,
                    [
                        "verification_required" => true,
                        "doctor_id" => (int)$doctor->id,
                    ]
                );
            }
        }

        $doctor = $doctorsTable->get($doctor->id, [
            'contain' => [
                'Users',
                'Specialties',
                'DoctorProfiles',
                'DoctorQualifications',
                'DoctorExperiences',
                'DoctorSchedules',
            ],
        ]);

        $doctors = [$doctor];
        $this->attachStats($doctors);

        $serializer = new DoctorResponseSerializer();

        return $this->respond([
            "doctor" => $serializer->serializeAdminDoctorDetail($doctors[0]),
            "credentials" => [
                "login" => $data["email"] ?: $data["phone"],
                "temporary_password" => $temporaryPassword,
            ],
        ], 201);
    }

    public function edit($id)
    {
        $doctorsTable = $this->fetchTable("Doctors");
        $profilesTable = $this->fetchTable("DoctorProfiles");
        $data = $this->request->getData();

        $connection = $doctorsTable->getConnection();

        if ($profilesTable->getConnection() !== $connection) {
            throw new \LogicException('DOCTOR_EDIT_CONNECTION_MISMATCH');
        }

        $profileFields = array_intersect_key($data, array_flip([
            "display_name", "biography", "years_of_experience", "consultation_fee",
            "hospital_name", "specialty_tags", "default_room",
        ]));

        $actorId = $this->currentUserId();
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);

        $doctor = $connection->transactional(function ($connection) use (
            $doctorsTable,
            $profilesTable,
            $id,
            $data,
            $profileFields,
            $audit,
            $actorId
        ) {
            DoctorEmploymentLock::acquire($connection, (int)$id);

            $doctor = $doctorsTable->get($id);
            $doctor = $doctorsTable->patchEntity($doctor, $data);
            $doctorsTable->saveOrFail($doctor);

            if (!empty($profileFields)) {
                $profile = $profilesTable->find()
                    ->where(["doctor_id" => $id])
                    ->firstOrFail();

                $profile = $profilesTable->patchEntity($profile, $profileFields);
                $profilesTable->saveOrFail($profile);
            }

            $audit->log(
                $connection,
                $actorId,
                'update_doctor',
                'Doctor',
                (int)$doctor->id,
                [
                    'profile_fields' => array_keys($profileFields),
                ],
                null
            );

            return $doctor;
        });

        return $this->respond(["doctor" => $doctor]);
    }

    public function delete($id)
    {
        // Không xóa cứng dữ liệu y tế - chỉ vô hiệu hóa tài khoản.
        $doctorsTable = $this->fetchTable("Doctors");
        $connection = $doctorsTable->getConnection();

        $actorId = $this->currentUserId();
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());
        $audit = $logger->forTransaction($connection);

        $connection->transactional(function ($connection) use (
            $doctorsTable,
            $id,
            $audit,
            $actorId
        ) {
            DoctorEmploymentLock::acquire($connection, (int)$id);

            $doctor = $doctorsTable->get($id);
            $doctor->employment_status = "inactive";
            $doctorsTable->saveOrFail($doctor);

            $audit->log(
                $connection,
                $actorId,
                'deactivate_doctor',
                'Doctor',
                (int)$doctor->id,
                [],
                null
            );
        });

        return $this->respond(["message" => "Đã vô hiệu hóa bác sĩ."]);
    }

    /** Gắn thống kê thật: đánh giá, tổng bệnh nhân, lịch hẹn trong tuần */
    private function attachStats(array &$doctors): void
    {
        if (empty($doctors)) {
            return;
        }

        $ids = array_map(fn($d) => $d->id, $doctors);
        $appointmentsTable = $this->fetchTable('Appointments');
        $reviewsTable = $this->fetchTable('DoctorReviews');

        $ratingStats = $reviewsTable->find()
            ->select([
                'doctor_id' => 'doctor_id',
                'avg_rating' => $reviewsTable->find()->func()->avg('rating'),
                'review_count' => $reviewsTable->find()->func()->count('*'),
            ])
            ->where(['doctor_id IN' => $ids])
            ->group('doctor_id')
            ->all()->indexBy('doctor_id')->toArray();

        $patientStats = $appointmentsTable->find()
            ->select(['doctor_id' => 'doctor_id', 'total' => $appointmentsTable->find()->func()->count('DISTINCT patient_id')])
            ->where(['doctor_id IN' => $ids, 'status' => 'completed'])
            ->group('doctor_id')
            ->all()->indexBy('doctor_id')->toArray();

        $weekStart = FrozenTime::now()->startOfWeek()->toDateTimeString();
        $weekEnd = FrozenTime::now()->endOfWeek()->toDateTimeString();
        $weekStats = $appointmentsTable->find()
            ->select(['doctor_id' => 'doctor_id', 'total' => $appointmentsTable->find()->func()->count('*')])
            ->where(['doctor_id IN' => $ids, 'scheduled_at >=' => $weekStart, 'scheduled_at <=' => $weekEnd])
            ->group('doctor_id')
            ->all()->indexBy('doctor_id')->toArray();

        foreach ($doctors as $doctor) {
            $r = $ratingStats[$doctor->id] ?? null;
            $doctor->rating_average = $r ? round((float)$r->avg_rating, 1) : null;
            $doctor->rating_count = $r ? (int)$r->review_count : 0;
            $doctor->total_patients = isset($patientStats[$doctor->id]) ? (int)$patientStats[$doctor->id]->total : 0;
            $doctor->appointments_this_week = isset($weekStats[$doctor->id]) ? (int)$weekStats[$doctor->id]->total : 0;
        }
    }

    private function isConstraintViolation(
        QueryException $exception,
        string $constraint
    ): bool {
        for (
            $current = $exception;
            $current !== null;
            $current = $current->getPrevious()
        ) {
            if (str_contains($current->getMessage(), $constraint)) {
                return true;
            }
        }

        return false;
    }

    protected function issueEmailVerification(
        int $userId,
        string $email
    ): void {
        (new EmailVerificationService(
            $this->fetchTable("EmailVerificationTokens")
        ))->issue($userId, $email);
    }
}