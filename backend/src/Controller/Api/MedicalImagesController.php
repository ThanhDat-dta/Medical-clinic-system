<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Integration\Storage\S3StorageProvider;
use Cake\Core\Configure;

/**
 * Upload hình ảnh y tế (vết thương từ bệnh nhân, kết quả xét nghiệm từ bác sĩ).
 * File thật lưu trên private S3-compatible storage, DB chỉ lưu storage_key.
 * Giới hạn: tối đa 2-3 ảnh/lần chụp thông thường, dung lượng theo cấu hình .env.
 */
class MedicalImagesController extends AppController
{
    public function add()
    {
        $file = $this->request->getUploadedFiles()["file"] ?? null;
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError("Vui lòng chọn file hợp lệ để tải lên.", 422);
        }

        $maxSizeMb = Configure::read("Storage.maxFileSizeMb", 30);
        if ($file->getSize() > $maxSizeMb * 1024 * 1024) {
            return $this->respondError("Dung lượng file vượt quá giới hạn {$maxSizeMb}MB.", 422);
        }

        $data = $this->request->getData();
        $destinationKey = sprintf(
            "medical-images/%s/%s-%s",
            $data["patient_id"],
            uniqid(),
            $file->getClientFilename()
        );

        $tmpPath = sys_get_temp_dir() . "/" . uniqid();
        $file->moveTo($tmpPath);

        $storage = new S3StorageProvider();
        $storageKey = $storage->upload($tmpPath, $destinationKey);

        $table = $this->fetchTable("MedicalImages");
        $entity = $table->newEntity([
            "patient_id" => $data["patient_id"],
            "appointment_id" => $data["appointment_id"] ?? null,
            "uploaded_by" => $this->currentUserRole() === "doctor" ? "doctor" : "patient",
            "uploader_id" => $this->currentUserId(),
            "image_type" => $data["image_type"] ?? "other",
            "storage_key" => $storageKey,
            "file_size_kb" => (int)($file->getSize() / 1024),
            "visibility" => $data["visibility"] ?? "treating_doctor_only",
        ]);
        $table->saveOrFail($entity);

        return $this->respond(["medical_image" => $entity], 201);
    }
}
