<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use App\Service\PrivateFileStorageService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use RuntimeException;

class QualificationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    public function index()
    {
        $doctor = $this->currentDoctor();
        $qualifications = $this->fetchTable('DoctorQualifications')->find()
            ->where(['doctor_id' => $doctor->id])
            ->order(['id' => 'DESC'])
            ->all();

        $items = [];
        foreach ($qualifications as $qualification) {
            $items[] = $this->publicQualificationData($qualification);
        }

        return $this->respond(['qualifications' => $items]);
    }

    public function add()
    {
        $doctor = $this->currentDoctor();
        $data = $this->request->getData();
        $fields = $this->validatedFields($data);
        if (isset($fields['error'])) {
            return $this->respondError($fields['error'], 422);
        }

        $file = $this->request->getUploadedFile('certificate');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError('Tải lên bản scan hoặc ảnh bằng cấp/giấy phép để gửi xác minh.', 422);
        }

        try {
            $uploaded = $this->storeCertificate($file, (int)$doctor->id);
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $table = $this->fetchTable('DoctorQualifications');
        $qualification = $table->newEntity([
            ...$fields,
            'doctor_id' => $doctor->id,
            'certificate_file' => $uploaded['storage_key'],
            'verified_status' => 'pending',
        ]);
        try {
            $table->saveOrFail($qualification);
        } catch (\Throwable $exception) {
            try {
                (new PrivateFileStorageService())->delete($uploaded['storage_key']);
            } catch (\Throwable $cleanupException) {
                \Cake\Log\Log::error('Unable to remove orphaned qualification file: ' . $cleanupException->getMessage());
            }
            throw $exception;
        }

        return $this->respond([
            'qualification' => $this->publicQualificationData($qualification),
        ], 201);
    }

    public function uploadDocument($id)
    {
        $doctor = $this->currentDoctor();
        $table = $this->fetchTable('DoctorQualifications');
        $qualification = $table->find()
            ->where(['id' => $id, 'doctor_id' => $doctor->id])
            ->firstOrFail();
        $file = $this->request->getUploadedFile('certificate');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError('Chọn tệp bằng cấp/giấy phép hợp lệ.', 422);
        }

        try {
            $uploaded = $this->storeCertificate($file, (int)$doctor->id);
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $oldStorageKey = $qualification->certificate_file;
        $qualification->certificate_file = $uploaded['storage_key'];
        $qualification->verified_status = 'pending';
        try {
            $table->saveOrFail($qualification);
        } catch (\Throwable $exception) {
            try {
                (new PrivateFileStorageService())->delete($uploaded['storage_key']);
            } catch (\Throwable $cleanupException) {
                \Cake\Log\Log::error('Unable to remove orphaned replacement qualification file: ' . $cleanupException->getMessage());
            }
            throw $exception;
        }

        if ($oldStorageKey) {
            (new PrivateFileStorageService())->delete((string)$oldStorageKey);
        }

        return $this->respond([
            'qualification' => $this->publicQualificationData($qualification),
        ]);
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function storeCertificate($file, int $doctorId): array
    {
        $maxSizeMb = (int)Configure::read('Storage.maxFileSizeMb', 30);
        return (new PrivateFileStorageService())->upload(
            $file,
            sprintf('doctor-qualifications/%d', $doctorId),
            min($maxSizeMb, 10) * 1024 * 1024,
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp']
        );
    }

    private function validatedFields(array $data): array
    {
        $fields = [];
        foreach (['qualification_type', 'institution', 'title'] as $field) {
            $value = trim((string)($data[$field] ?? ''));
            if ($value === '' || mb_strlen($value) > 255) {
                return ['error' => 'Loại bằng cấp, cơ sở đào tạo và tên bằng cấp là bắt buộc, tối đa 255 ký tự.'];
            }
            $fields[$field] = $value;
        }
        if (mb_strlen($fields['qualification_type']) > 100) {
            return ['error' => 'Loại bằng cấp không được vượt quá 100 ký tự.'];
        }

        $year = filter_var($data['year'] ?? null, FILTER_VALIDATE_INT);
        if (!$year || $year < 1900 || $year > (int)date('Y')) {
            return ['error' => 'Năm cấp bằng không hợp lệ.'];
        }
        $fields['year'] = $year;

        return $fields;
    }

    private function publicQualificationData($qualification): array
    {
        return [
            'id' => (int)$qualification->id,
            'qualification_type' => (string)$qualification->qualification_type,
            'institution' => (string)$qualification->institution,
            'title' => (string)$qualification->title,
            'year' => (int)$qualification->year,
            'has_certificate_file' => (bool)$qualification->certificate_file,
            'verified_status' => (string)$qualification->verified_status,
        ];
    }
}
