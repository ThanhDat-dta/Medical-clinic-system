<?php
declare(strict_types=1);

namespace App\Integration\Storage;

use Aws\S3\S3Client;
use Cake\Core\Configure;

/**
 * S3StorageProvider - lưu trữ hình ảnh y tế trên private bucket S3-compatible.
 * Yêu cầu bảo mật: bucket private, TLS bắt buộc, encryption at rest (SSE-S3 hoặc
 * SSE-KMS bật ở phía bucket), truy cập chỉ qua signed URL có thời hạn ngắn.
 */
class S3StorageProvider implements StorageServiceInterface
{
    private S3Client $client;
    private string $bucket;

    public function __construct()
    {
        $config = Configure::read("Storage");
        $this->bucket = $config["bucket"];
        $this->client = new S3Client([
            "version" => "latest",
            "region" => $config["region"],
            "endpoint" => $config["endpoint"] ?: null,
            "use_path_style_endpoint" => (bool)$config["endpoint"],
            "credentials" => [
                "key" => $config["accessKey"],
                "secret" => $config["secretKey"],
            ],
        ]);
    }

    public function upload(string $localPath, string $destinationKey, string $contentType): string
    {
        $this->client->putObject([
            "Bucket" => $this->bucket,
            "Key" => $destinationKey,
            "SourceFile" => $localPath,
            "ContentType" => $contentType,
            "ServerSideEncryption" => "AES256",
            "ACL" => "private",
        ]);

        return $destinationKey;
    }

    public function getSignedUrl(string $storageKey, int $ttlMinutes = 15): string
    {
        $command = $this->client->getCommand("GetObject", [
            "Bucket" => $this->bucket,
            "Key" => $storageKey,
        ]);

        $request = $this->client->createPresignedRequest($command, "+{$ttlMinutes} minutes");
        return (string)$request->getUri();
    }

    public function delete(string $storageKey): bool
    {
        $this->client->deleteObject(["Bucket" => $this->bucket, "Key" => $storageKey]);
        return true;
    }
}
