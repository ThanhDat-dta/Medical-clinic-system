<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\Storage\StorageProviderFactory;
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

    private const MAX_READ_SIZE_BYTES = 30 * 1024 * 1024;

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
            $storageKey = StorageProviderFactory::create()->upload($temporaryPath, $key, $mimeType);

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

    /**
     * Đọc file private và xác minh MIME từ nội dung thực tế.
     *
     * @param list<string> $allowedMimeTypes
     * @return array{
     *     contents: string,
     *     mime_type: string,
     *     size_bytes: int,
     *     extension: string
     * }
     */
    public function read(
        string $storageKey,
        array $allowedMimeTypes,
        ?int $maxSizeBytes = null
    ): array {
        $maxBytes = $maxSizeBytes ?? self::MAX_READ_SIZE_BYTES;

        if (
            $storageKey === '' ||
            !preg_match(
                '/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}(?:\/[a-zA-Z0-9][a-zA-Z0-9._-]{0,127})*\z/',
                $storageKey
            )
        ) {
            throw new RuntimeException('Storage key không hợp lệ.');
        }

        if (
            $maxBytes < 1 ||
            $maxBytes > self::MAX_READ_SIZE_BYTES ||
            $allowedMimeTypes === []
        ) {
            throw new RuntimeException('Giới hạn đọc file hoặc MIME không hợp lệ.');
        }

        foreach ($allowedMimeTypes as $mimeType) {
            if (!is_string($mimeType) || !isset(self::MIME_EXTENSIONS[$mimeType])) {
                throw new RuntimeException('MIME type không được hỗ trợ.');
            }
        }

        $result = StorageProviderFactory::create()->read(
            $storageKey,
            $maxBytes
        );

        $contents = $result['contents'] ?? null;

        if (!is_string($contents)) {
            throw new RuntimeException('Storage provider trả về nội dung không hợp lệ.');
        }

        $actualSize = strlen($contents);

        if (
            $actualSize < 1 ||
            $actualSize > $maxBytes ||
            ($result['size_bytes'] ?? null) !== $actualSize
        ) {
            throw new RuntimeException('Kích thước file lưu trữ không hợp lệ.');
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        if (
            !is_string($mimeType) ||
            !in_array($mimeType, $allowedMimeTypes, true) ||
            !isset(self::MIME_EXTENSIONS[$mimeType])
        ) {
            throw new RuntimeException('Định dạng file lưu trữ không được hỗ trợ.');
        }

        return [
            'contents' => $contents,
            'mime_type' => $mimeType,
            'size_bytes' => $actualSize,
            'extension' => self::MIME_EXTENSIONS[$mimeType],
        ];
    }

    public function signedUrl(string $storageKey): string
    {
        $ttlMinutes = (int)Configure::read('Storage.signedUrlTtlMinutes', 15);
        if ($ttlMinutes < 1 || $ttlMinutes > 60) {
            throw new RuntimeException('Thời hạn liên kết lưu trữ không hợp lệ.');
        }

        return StorageProviderFactory::create()->getSignedUrl($storageKey, $ttlMinutes);
    }

    public function delete(string $storageKey): void
    {
        StorageProviderFactory::create()->delete($storageKey);
    }
}
