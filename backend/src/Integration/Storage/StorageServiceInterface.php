<?php
declare(strict_types=1);

namespace App\Integration\Storage;

/**
 * Interface generic cho lưu trữ file y tế (private object storage,
 * S3-compatible). Database chỉ lưu storage_key trả về từ đây, KHÔNG lưu
 * file trực tiếp trong thư mục public của server.
 */
interface StorageServiceInterface
{
    /** Upload file, trả về storage_key (không phải public URL). */
    public function upload(string $localPath, string $destinationKey, string $contentType): string;

    public function read(string $storageKey, int $maxBytes): array;

    /** Sinh signed URL có thời hạn để client tải/xem file private. */
    public function getSignedUrl(string $storageKey, int $ttlMinutes = 15): string;

    public function delete(string $storageKey): bool;
}
