<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\PrivateFileStorageService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use RuntimeException;

/**
 * Upload hình ảnh y tế (vết thương từ bệnh nhân, kết quả xét nghiệm từ bác sĩ).
 * File thật lưu trên private S3-compatible storage, DB chỉ lưu storage_key.
 * Giới hạn: tối đa 2-3 ảnh/lần chụp thông thường, dung lượng theo cấu hình .env.
 */
class MedicalImagesController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        if ($this->currentUserRole() === 'admin') {
            $this->logSensitiveAccess('access_medical_images', 'MedicalImageCollection', null, false);
        }
        $this->requireRole(['patient', 'doctor']);
        $this->requireActiveDoctor();
    }

    public function index()
    {
        $role = $this->currentUserRole();
        $patientId = filter_var($this->request->getQuery('patient_id'), FILTER_VALIDATE_INT);

        if ($role === 'patient') {
            $patient = $this->fetchTable('Patients')->find()
                ->where(['user_id' => $this->currentUserId()])
                ->firstOrFail();
            $patientId = (int)$patient->id;
        } elseif (!$patientId) {
            return $this->respondError('Cần cung cấp mã bệnh nhân.', 422);
        }

        $images = $this->fetchTable('MedicalImages')->find()
            ->where(['patient_id' => $patientId])
            ->order(['created_at' => 'DESC'])
            ->limit(100)
            ->all();

        $visibleImages = [];
        foreach ($images as $image) {
            $allowed = $this->canAccessImage($image);
            $this->logSensitiveAccess('view_medical_image', 'MedicalImage', (int)$image->id, $allowed);
            if ($allowed) {
                $visibleImages[] = $this->publicImageData($image);
            }
        }

        return $this->respond(['medical_images' => $visibleImages]);
    }

    public function add()
    {
        $role = $this->currentUserRole();
        if (!in_array($role, ['patient', 'doctor'], true)) {
            return $this->respondError('Vai trò hiện tại không được tải ảnh y tế.', 403);
        }

        $file = $this->request->getUploadedFile('file');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError('Vui lòng chọn tệp hợp lệ để tải lên.', 422);
        }

        $data = $this->request->getData();
        $patientId = filter_var($data['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $appointmentId = isset($data['appointment_id']) && $data['appointment_id'] !== ''
            ? filter_var($data['appointment_id'], FILTER_VALIDATE_INT)
            : null;

        if ($role === 'patient') {
            $patient = $this->fetchTable('Patients')->find()
                ->where(['user_id' => $this->currentUserId()])
                ->firstOrFail();
            $patientId = (int)$patient->id;
        }
        if (!$patientId || ($appointmentId !== null && !$appointmentId)) {
            return $this->respondError('Thông tin bệnh nhân hoặc lịch khám không hợp lệ.', 422);
        }

        if ($appointmentId !== null) {
            $appointmentQuery = $this->fetchTable('Appointments')->find()
                ->where([
                    'id' => $appointmentId,
                    'patient_id' => $patientId,
                ]);
            if ($role === 'doctor') {
                $doctor = $this->fetchTable('Doctors')->find()
                    ->where(['user_id' => $this->currentUserId()])
                    ->firstOrFail();
                $appointmentQuery->where(['doctor_id' => $doctor->id]);
            }
            if (!$appointmentQuery->first()) {
                return $this->respondError('Lịch khám không thuộc bệnh nhân hoặc bác sĩ hiện tại.', 403);
            }
        } elseif ($role === 'doctor') {
            return $this->respondError('Bác sĩ cần gắn tệp với lịch khám của bệnh nhân.', 422);
        }

        $imageType = (string)($data['image_type'] ?? 'other');
        if (!in_array($imageType, ['wound_photo', 'lab_result', 'prescription_scan', 'other'], true)) {
            return $this->respondError('Loại ảnh y tế không hợp lệ.', 422);
        }

        $visibility = (string)($data['visibility'] ?? 'treating_doctor_only');
        $allowedVisibility = $role === 'patient'
            ? ['treating_doctor_only', 'private']
            : ['treating_doctor_only', 'clinic_doctors', 'private'];
        if (!in_array($visibility, $allowedVisibility, true)) {
            return $this->respondError('Phạm vi chia sẻ ảnh không hợp lệ.', 422);
        }

        $maxSizeMb = (int)Configure::read('Storage.maxFileSizeMb', 30);
        try {
            $uploaded = (new PrivateFileStorageService())->upload(
                $file,
                sprintf('medical-images/%d', $patientId),
                $maxSizeMb * 1024 * 1024,
                ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf']
            );
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $table = $this->fetchTable("MedicalImages");
        $entity = $table->newEntity([
            'patient_id' => $patientId,
            'appointment_id' => $appointmentId,
            'uploaded_by' => $role,
            'uploader_id' => $this->currentUserId(),
            'image_type' => $imageType,
            'storage_key' => $uploaded['storage_key'],
            'file_size_kb' => (int)ceil($uploaded['size_bytes'] / 1024),
            'visibility' => $visibility,
        ]);
        try {
            $table->saveOrFail($entity);
        } catch (\Throwable $exception) {
            try {
                (new PrivateFileStorageService())->delete($uploaded['storage_key']);
            } catch (\Throwable $cleanupException) {
                \Cake\Log\Log::error('Unable to remove orphaned medical image: ' . $cleanupException->getMessage());
            }
            throw $exception;
        }

        $this->logSensitiveAccess('upload_medical_image', 'MedicalImage', (int)$entity->id, true);
        return $this->respond(['medical_image' => $this->publicImageData($entity)], 201);
    }

    public function url($id)
    {
        $image = $this->fetchTable('MedicalImages')->get($id);
        $allowed = $this->canAccessImage($image);
        $this->logSensitiveAccess('download_medical_image', 'MedicalImage', (int)$image->id, $allowed);
        if (!$allowed) {
            return $this->respondError('Bạn không có quyền xem tệp y tế này.', 403);
        }

        return $this->respond([
            'url' => (new PrivateFileStorageService())->signedUrl((string)$image->storage_key),
        ]);
    }

    public function content($id)
    {
        $image = $this->fetchTable('MedicalImages')->get($id);

        $allowed = $this->canAccessImage($image);
        $this->logSensitiveAccess(
            'download_medical_image',
            'MedicalImage',
            (int)$image->id,
            $allowed
        );

        if (!$allowed) {
            return $this->respondError(
                'Bạn không có quyền xem tệp y tế này.',
                403
            );
        }

        $maxSizeMb = (int)Configure::read('Storage.maxFileSizeMb', 30);
        $maxBytes = min($maxSizeMb, 30) * 1024 * 1024;

        if ($maxBytes < 1) {
            return $this->respondError(
                'Cấu hình giới hạn file không hợp lệ.',
                503
            );
        }

        try {
            $file = (new PrivateFileStorageService())->read(
                (string)$image->storage_key,
                [
                    'image/jpeg',
                    'image/png',
                    'image/gif',
                    'image/webp',
                    'application/pdf',
                ],
                $maxBytes
            );
        } catch (\Throwable $exception) {
            \Cake\Log\Log::error(
                'Unable to read medical image: ' . $exception->getMessage()
            );

            return $this->respondError(
                'Không thể đọc tệp y tế.',
                500
            );
        }

        $filename = sprintf(
            'medical-image-%d.%s',
            (int)$image->id,
            $file['extension']
        );

        $this->response = $this->response
            ->withType($file['mime_type'])
            ->withHeader('Content-Length', (string)$file['size_bytes'])
            ->withHeader('Content-Disposition', 'inline; filename="' . $filename . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withStringBody($file['contents']);

        return $this->response;
    }

    private function canAccessImage($image): bool
    {
        $role = $this->currentUserRole();
        if ($role === 'admin') {
            return true;
        }

        if ($role === 'patient') {
            $patientId = $this->fetchTable('Patients')->find()
                ->where(['user_id' => $this->currentUserId()])
                ->select(['id'])
                ->first()?->id;
            return $patientId && (int)$patientId === (int)$image->patient_id;
        }

        if ($role !== 'doctor') {
            return false;
        }

        if ($image->visibility === 'private') {
            return (int)$image->uploader_id === $this->currentUserId();
        }

        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->first();
        if (!$doctor) {
            return false;
        }

        if ($image->visibility === 'designated_doctors') {
            return $this->fetchTable('MedicalImageShares')->exists([
                'medical_image_id' => $image->id,
                'doctor_id' => $doctor->id,
            ]);
        }

        $appointmentQuery = $this->fetchTable('Appointments')->find()
            ->where([
                'doctor_id' => $doctor->id,
                'patient_id' => $image->patient_id,
            ]);
        if ($image->appointment_id) {
            $appointmentQuery->where(['id' => $image->appointment_id]);
        }
        return $appointmentQuery->count() > 0;
    }

    private function publicImageData($image): array
    {
        return [
            'id' => (int)$image->id,
            'patient_id' => (int)$image->patient_id,
            'appointment_id' => $image->appointment_id ? (int)$image->appointment_id : null,
            'uploaded_by' => (string)$image->uploaded_by,
            'image_type' => (string)$image->image_type,
            'file_size_kb' => (int)$image->file_size_kb,
            'visibility' => (string)$image->visibility,
            'created_at' => $image->created_at?->toIso8601String(),
        ];
    }
}
