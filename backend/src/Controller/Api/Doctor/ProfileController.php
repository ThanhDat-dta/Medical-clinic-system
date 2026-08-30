<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use Cake\Event\EventInterface;

/** "Cài đặt" - bác sĩ tự chỉnh sửa hồ sơ cá nhân của mình */
class ProfileController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    public function me()
    {
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->contain(['Users', 'DoctorProfiles', 'Specialties'])
            ->firstOrFail();

        return $this->respond(['doctor' => $doctor]);
    }

    public function updateMe()
    {
        $data = $this->request->getData();
        $doctorsTable = $this->fetchTable('Doctors');
        $doctor = $doctorsTable->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        // Chuyên khoa (bảng doctors)
        if (!empty($data['primary_specialty_id'])) {
            $doctor->primary_specialty_id = $data['primary_specialty_id'];
            $doctorsTable->save($doctor);
        }

        // Hồ sơ chuyên môn (bảng doctor_profiles)
        $profilesTable = $this->fetchTable('DoctorProfiles');
        $profile = $profilesTable->find()->where(['doctor_id' => $doctor->id])->firstOrFail();
        $profileFields = array_intersect_key($data, array_flip([
            'display_name', 'biography', 'years_of_experience', 'default_room',
        ]));
        if (!empty($profileFields)) {
            $profilesTable->patchEntity($profile, $profileFields);
            $profilesTable->saveOrFail($profile);
        }

        // Số điện thoại (bảng users)
        if (!empty($data['phone'])) {
            $usersTable = $this->fetchTable('Users');
            $user = $usersTable->get($this->currentUserId());
            $user->phone = $data['phone'];
            $usersTable->save($user);
        }

        return $this->respond(['message' => 'Đã cập nhật hồ sơ thành công.']);
    }
}