<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\Storage\S3StorageProvider;
use Cake\Core\Configure;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

class PrivateFileStorageService
{
    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function upload(
        UploadedFileInterface $file,
        string $directory,
        int $maxSizeBytes,
        array $allowedMimeTypes
    ): array {
        if ($file->getError() !== UPLOAD_ERR_OK || !$file->getSize()) {
            throw new RuntimeException('Tệp tải lên không hợp lệ.');
        }
        if ($file->getSize() > $maxSizeBytes) {
            throw new RuntimeException('Dung lượng tệp vượt quá giới hạn cho phép.');
        }

        $temporaryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        try {
            $file->moveTo($temporaryPath);
            $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
            if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes, true)) {
                throw new RuntimeException('Định dạng tệp không được hỗ trợ.');
            }

            $extension = self::MIME_EXTENSIONS[$mimeType] ?? null;
            if ($extension === null) {
                throw new RuntimeException('Không xác định được phần mở rộng của tệp.');
            }

            $key = sprintf('%s/%s.%s', trim($directory, '/'), bin2hex(random_bytes(16)), $extension);
            $storageKey = (new S3StorageProvider())->upload($temporaryPath, $key, $mimeType);

            return [
                'storage_key' => $storageKey,
                'size_bytes' => (int)$file->getSize(),
                'mime_type' => $mimeType,
            ];
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    public function signedUrl(string $storageKey): string
    {
        $ttlMinutes = (int)Configure::read('Storage.signedUrlTtlMinutes', 15);
        if ($ttlMinutes < 1 || $ttlMinutes > 60) {
            throw new RuntimeException('Thời hạn liên kết lưu trữ không hợp lệ.');
        }

        return (new S3StorageProvider())->getSignedUrl($storageKey, $ttlMinutes);
    }

    public function delete(string $storageKey): void
    {
        (new S3StorageProvider())->delete($storageKey);
    }
}
