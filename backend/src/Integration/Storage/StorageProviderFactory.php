<?php
declare(strict_types=1);

namespace App\Integration\Storage;

use Cake\Core\Configure;
use RuntimeException;

final class StorageProviderFactory
{
    public static function create(): StorageServiceInterface
    {
        $provider = strtolower(trim((string)Configure::read(
            'Storage.provider',
            's3'
        )));

        return match ($provider) {
            's3' => new S3StorageProvider(),
            'local' => new LocalStorageProvider(),
            default => throw new RuntimeException(
                'Unsupported STORAGE_PROVIDER: ' . $provider
            ),
        };
    }
}
