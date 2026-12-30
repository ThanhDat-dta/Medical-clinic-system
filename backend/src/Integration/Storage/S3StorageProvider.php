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
    private S3Client $presignClient;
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

        $publicEndpoint = trim((string)($config["publicEndpoint"] ?? ""));

        $this->presignClient = $publicEndpoint !== ""
            ? new S3Client([
                "version" => "latest",
                "region" => $config["region"],
                "endpoint" => $publicEndpoint,
                "use_path_style_endpoint" => true,
                "credentials" => [
                    "key" => $config["accessKey"],
                    "secret" => $config["secretKey"],
                ],
            ])
            : $this->client;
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

    /**
     * @return array{contents: string, size_bytes: int}
     */
    public function read(string $storageKey, int $maxBytes): array
    {
        if ($storageKey === '' || $maxBytes < 1 || $maxBytes >= PHP_INT_MAX) {
            throw new \RuntimeException('Invalid storage read request.');
        }

        $result = $this->client->getObject([
            'Bucket' => $this->bucket,
            'Key' => $storageKey,
            'Range' => sprintf('bytes=0-%d', $maxBytes),
        ]);

        $body = $result['Body'] ?? null;

        if (
            !is_object($body) ||
            !method_exists($body, 'read') ||
            !method_exists($body, 'eof')
        ) {
            throw new \RuntimeException('Storage response has no readable body.');
        }

        $contents = '';

        while (strlen($contents) <= $maxBytes && !$body->eof()) {
            $remaining = ($maxBytes + 1) - strlen($contents);
            $chunk = $body->read(min(8192, $remaining));

            if (!is_string($chunk) || $chunk === '') {
                if (!$body->eof()) {
                    throw new \RuntimeException('Cannot read storage response.');
                }

                break;
            }

            $contents .= $chunk;
        }

        $size = strlen($contents);

        if ($size === 0) {
            throw new \RuntimeException('Stored file is empty.');
        }

        if ($size > $maxBytes) {
            throw new \RuntimeException('Stored file exceeds the read size limit.');
        }

        return [
            'contents' => $contents,
            'size_bytes' => $size,
        ];
    }

    public function getSignedUrl(string $storageKey, int $ttlMinutes = 15): string
    {
        $command = $this->presignClient->getCommand("GetObject", [
            "Bucket" => $this->bucket,
            "Key" => $storageKey,
        ]);

        $request = $this->presignClient->createPresignedRequest($command, "+{$ttlMinutes} minutes");
        return (string)$request->getUri();
    }

    public function delete(string $storageKey): bool
    {
        $this->client->deleteObject(["Bucket" => $this->bucket, "Key" => $storageKey]);
        return true;
    }
}
