<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\PrivateFileStorageService;
use Cake\Event\EventInterface;

/**
 * "Xác nhận thông tin" - admin duyệt/từ chối hồ sơ bằng cấp/chứng chỉ bác sĩ
 * gửi lên (bảng doctor_qualifications, cột verified_status).
 */
class DoctorVerificationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $status = $this->request->getQuery('status', 'pending');
        if (!in_array($status, ['pending', 'verified', 'rejected', 'all'], true)) {
            return $this->respondError('Trạng thái xác minh không hợp lệ.', 422);
        }
        $query = $this->fetchTable('DoctorQualifications')->find()
            ->contain(['Doctors.DoctorProfiles', 'Doctors.Specialties'])
            ->order(['DoctorQualifications.id' => 'DESC']);

        if ($status !== 'all') {
            $query->where(['verified_status' => $status]);
        }

        $qualifications = [];
        foreach ($query->all() as $qualification) {
            $qualificationData = $qualification->toArray();
            $qualificationData['has_certificate_file'] = (bool)$qualification->certificate_file;
            unset($qualificationData['certificate_file']);
            $qualifications[] = $qualificationData;
        }

        return $this->respond(['qualifications' => $qualifications]);
    }

    public function document($id)
    {
        $qualification = $this->fetchTable('DoctorQualifications')->get($id);
        if (!$qualification->certificate_file) {
            return $this->respondError('Hồ sơ này chưa có tệp bằng cấp/giấy phép.', 404);
        }

        return $this->respond([
            'url' => (new PrivateFileStorageService())->signedUrl((string)$qualification->certificate_file),
        ]);
    }

    public function approve($id)
    {
        $table = $this->fetchTable('DoctorQualifications');
        $qualification = $table->get($id);
        if (!$qualification->certificate_file) {
            return $this->respondError('Chưa thể xác minh khi chưa có bản scan hoặc ảnh bằng cấp/giấy phép.', 422);
        }
        $qualification->verified_status = 'verified';
        $table->saveOrFail($qualification);

        return $this->respond(['message' => 'Đã xác nhận hồ sơ bác sĩ.']);
    }

    public function reject($id)
    {
        $table = $this->fetchTable('DoctorQualifications');
        $qualification = $table->get($id);
        $qualification->verified_status = 'rejected';
        $table->saveOrFail($qualification);

        return $this->respond(['message' => 'Đã từ chối hồ sơ.']);
    }
}