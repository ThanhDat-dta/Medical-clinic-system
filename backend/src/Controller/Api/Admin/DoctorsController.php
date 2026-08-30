<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;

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

        return $this->respond(["doctors" => $doctors]);
    }

    public function view($id)
    {
        $doctor = $this->fetchTable("Doctors")->get($id, contain: [
            "Users", "Specialties", "DoctorProfiles", "DoctorQualifications", "DoctorExperiences", "DoctorSchedules",
        ]);

        return $this->respond(["doctor" => $doctor]);
    }

    public function add()
    {
        $data = $this->request->getData();
        $usersTable = $this->fetchTable("Users");
        $doctorsTable = $this->fetchTable("Doctors");

        return $usersTable->getConnection()->transactional(function () use ($data, $usersTable, $doctorsTable) {
            $user = $usersTable->newEntity([
                "email" => $data["email"] ?? null,
                "phone" => $data["phone"] ?? null,
                "password_hash" => password_hash($data["temporary_password"] ?? bin2hex(random_bytes(6)), PASSWORD_BCRYPT),
                "role" => "doctor",
                "email_verified_at" => new \Cake\I18n\FrozenTime(), // admin tạo thì coi như đã xác thực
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

            $this->fetchTable("DoctorProfiles")->save($this->fetchTable("DoctorProfiles")->newEntity([
                "doctor_id" => $doctor->id,
                "display_name" => $data["display_name"],
                "biography" => $data["biography"] ?? null,
                "years_of_experience" => $data["years_of_experience"] ?? 0,
                "consultation_fee" => $data["consultation_fee"] ?? 300000,
                "hospital_name" => $data["hospital_name"] ?? null,
                "specialty_tags" => $data["specialty_tags"] ?? null,
            ]));

            return $this->respond(["doctor" => $doctor], 201);
        });
    }

    public function edit($id)
    {
        $doctorsTable = $this->fetchTable("Doctors");
        $doctor = $doctorsTable->get($id);
        $data = $this->request->getData();

        $doctor = $doctorsTable->patchEntity($doctor, $data);
        $doctorsTable->saveOrFail($doctor);

        $profileFields = array_intersect_key($data, array_flip([
            "display_name", "biography", "years_of_experience", "consultation_fee",
            "hospital_name", "specialty_tags",
        ]));

        if (!empty($profileFields)) {
            $profilesTable = $this->fetchTable("DoctorProfiles");
            $profile = $profilesTable->find()->where(["doctor_id" => $id])->firstOrFail();
            $profile = $profilesTable->patchEntity($profile, $profileFields);
            $profilesTable->saveOrFail($profile);
        }

        return $this->respond(["doctor" => $doctor]);
    }

    public function delete($id)
    {
        // Không xóa cứng dữ liệu y tế - chỉ vô hiệu hóa tài khoản.
        $doctorsTable = $this->fetchTable("Doctors");
        $doctor = $doctorsTable->get($id);
        $doctor->employment_status = "inactive";
        $doctorsTable->saveOrFail($doctor);

        return $this->respond(["message" => "Đã vô hiệu hóa bác sĩ."]);
    }
}