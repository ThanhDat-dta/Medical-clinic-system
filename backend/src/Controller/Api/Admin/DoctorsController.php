<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\DoctorEmploymentLock;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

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

        return $this->respond(["doctors" => $doctors]);
    }

    public function view($id)
    {
        $doctor = $this->fetchTable("Doctors")->get($id, contain: [
            "Users", "Specialties", "DoctorProfiles", "DoctorQualifications", "DoctorExperiences", "DoctorSchedules",
        ]);

        $doctors = [$doctor];
        $this->attachStats($doctors);

        return $this->respond(["doctor" => $doctors[0]]);
    }

    public function add()
    {
        $data = $this->request->getData();
        $data["email"] = trim((string)($data["email"] ?? "")) ?: null;
        $data["phone"] = trim((string)($data["phone"] ?? "")) ?: null;
        $temporaryPassword = (string)($data["temporary_password"] ?? "");
        if (strlen($temporaryPassword) < 8) {
            return $this->respondError("Mật khẩu tạm phải có ít nhất 8 ký tự.", 422);
        }
        if (empty($data["email"]) && empty($data["phone"])) {
            return $this->respondError("Cần cung cấp email hoặc số điện thoại để bác sĩ đăng nhập.", 422);
        }

        $usersTable = $this->fetchTable("Users");
        $doctorsTable = $this->fetchTable("Doctors");
        $profilesTable = $this->fetchTable("DoctorProfiles");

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
                "email_verified_at" => new FrozenTime(),
                "is_active" => true,
            ]);
            $usersTable->saveOrFail($user);

            $doctor = $doctorsTable->newEntity([
                "user_id" => $user->id,
                "license_number" => $data["license_number"],
                "primary_specialty_id" => $data["primary_specialty_id"],
                "employment_status" => "active",
            ]);
            $doctorsTable->saveOrFail($doctor);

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

        return $this->respond([
            "doctor" => $doctor,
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
}