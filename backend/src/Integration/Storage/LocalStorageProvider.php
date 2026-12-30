<?php
declare(strict_types=1);

namespace App\Integration\Storage;

use Cake\Core\Configure;
use RuntimeException;

final class LocalStorageProvider implements StorageServiceInterface
{
    private string $root;
    private int $ownerUid;

    public function __construct()
    {
        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid')) {
            throw new RuntimeException(
                'Local storage requires a Linux runtime with POSIX support.'
            );
        }

        $configuredRoot = trim((string)Configure::read(
            'Storage.localRoot',
            '/var/www/private-files'
        ));

        if (
            $configuredRoot === '' ||
            !str_starts_with($configuredRoot, '/') ||
            str_contains($configuredRoot, "\0")
        ) {
            throw new RuntimeException('Local storage root must be an absolute Linux path.');
        }

        $normalizedRoot = rtrim($configuredRoot, '/');

        if ($normalizedRoot === '') {
            throw new RuntimeException('Filesystem root cannot be used for local storage.');
        }

        $this->ownerUid = posix_geteuid();

        $this->assertNoSymlinkComponents($normalizedRoot);

        $realRoot = realpath($normalizedRoot);

        if ($realRoot === false || $realRoot === '/') {
            throw new RuntimeException('Invalid local storage root.');
        }

        $this->assertPrivateDirectory($realRoot, 'Local storage root');

        $this->root = rtrim($realRoot, '/');
    }

    public function upload(
        string $localPath,
        string $destinationKey,
        string $contentType
    ): string {
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('Source file is not readable.');
        }

        $segments = $this->validateKey($destinationKey);
        $directory = $this->ensureDirectory(array_slice($segments, 0, -1));
        $filename = end($segments);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;

        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Destination already exists.');
        }

        $input = fopen($localPath, 'rb');

        if ($input === false) {
            throw new RuntimeException('Cannot open source file.');
        }

        // Apply a restrictive umask before creating the destination.
        $previousUmask = umask(0077);

        try {
            $output = @fopen($destination, 'xb');
        } finally {
            umask($previousUmask);
        }

        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Cannot create destination file.');
        }

        $success = false;

        try {
            if (!chmod($destination, 0600)) {
                throw new RuntimeException(
                    'Cannot secure destination file permissions.'
                );
            }

            $this->assertPrivateFile($destination);

            $copied = stream_copy_to_stream($input, $output);

            if ($copied === false || !fflush($output)) {
                throw new RuntimeException('Cannot write destination file.');
            }

            $success = true;
        } finally {
            fclose($input);
            fclose($output);

            if (!$success && is_file($destination) && !is_link($destination)) {
                unlink($destination);
            }
        }

        return implode('/', $segments);
    }

    /**
     * @return array{contents: string, size_bytes: int}
     */
    public function read(string $storageKey, int $maxBytes): array
    {
        if ($maxBytes < 1 || $maxBytes >= PHP_INT_MAX) {
            throw new RuntimeException('Invalid storage read size limit.');
        }

        $segments = $this->validateKey($storageKey);

        $parent = $this->resolveExistingDirectory(
            array_slice($segments, 0, -1)
        );

        if ($parent === null) {
            throw new RuntimeException('Stored file was not found.');
        }

        $target = $parent . DIRECTORY_SEPARATOR . end($segments);

        if (is_link($target) || !is_file($target)) {
            throw new RuntimeException('Stored file was not found.');
        }

        $this->assertPrivateFile($target);

        $pathStat = @lstat($target);

        if (
            $pathStat === false ||
            ($pathStat['mode'] & 0170000) !== 0100000
        ) {
            throw new RuntimeException('Stored file is not a regular file.');
        }

        $handle = @fopen($target, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Cannot open stored file.');
        }

        try {
            $stat = fstat($handle);

            if (
                $stat === false ||
                $stat['dev'] !== $pathStat['dev'] ||
                $stat['ino'] !== $pathStat['ino'] ||
                ($stat['mode'] & 0170000) !== 0100000 ||
                $stat['uid'] !== $this->ownerUid ||
                ($stat['mode'] & 0077) !== 0 ||
                ($stat['mode'] & 0600) !== 0600
            ) {
                throw new RuntimeException(
                    'Stored file changed or its ownership or permissions are not private.'
                );
            }

            if ($stat['size'] < 1 || $stat['size'] > $maxBytes) {
                throw new RuntimeException(
                    'Stored file is empty or exceeds the read size limit.'
                );
            }

            $contents = stream_get_contents($handle, $maxBytes + 1);

            if (!is_string($contents)) {
                throw new RuntimeException('Cannot read stored file.');
            }

            $size = strlen($contents);

            if ($size === 0 || $size > $maxBytes) {
                throw new RuntimeException(
                    'Stored file is empty or exceeds the read size limit.'
                );
            }

            return [
                'contents' => $contents,
                'size_bytes' => $size,
            ];
        } finally {
            fclose($handle);
        }
    }

    public function getSignedUrl(
        string $storageKey,
        int $ttlMinutes = 15
    ): string {
        throw new RuntimeException(
            'Local storage does not support signed URLs. Use the authenticated file endpoint.'
        );
    }

    public function delete(string $storageKey): bool
    {
        $segments = $this->validateKey($storageKey);
        $parent = $this->resolveExistingDirectory(
            array_slice($segments, 0, -1)
        );

        if ($parent === null) {
            return false;
        }

        $target = $parent . DIRECTORY_SEPARATOR . end($segments);

        if (is_link($target)) {
            throw new RuntimeException('Refusing to delete a symlink.');
        }

        if (!file_exists($target)) {
            return false;
        }

        if (!is_file($target)) {
            throw new RuntimeException('Storage target is not a regular file.');
        }

        $this->assertPrivateFile($target);

        return unlink($target);
    }

    /**
     * @return list<string>
     */
    private function validateKey(string $key): array
    {
        if (
            $key === '' ||
            str_contains($key, "\0") ||
            str_contains($key, '\\') ||
            str_starts_with($key, '/') ||
            str_ends_with($key, '/')
        ) {
            throw new RuntimeException('Invalid storage key.');
        }

        $segments = explode('/', $key);

        foreach ($segments as $segment) {
            if (
                $segment === '' ||
                $segment === '.' ||
                $segment === '..' ||
                !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}\z/', $segment)
            ) {
                throw new RuntimeException('Invalid storage key.');
            }
        }

        return $segments;
    }

    private function assertNoSymlinkComponents(string $absolutePath): void
    {
        if (!str_starts_with($absolutePath, '/')) {
            throw new RuntimeException('Storage path must be absolute.');
        }

        $segments = explode('/', trim($absolutePath, '/'));
        $current = '';

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('Invalid storage root path.');
            }

            $current .= '/' . $segment;

            if (is_link($current)) {
                throw new RuntimeException(
                    'Storage root path contains a symlink.'
                );
            }

            if (!is_dir($current)) {
                throw new RuntimeException(
                    'Storage root must already exist; automatic creation is disabled.'
                );
            }
        }
    }

    private function assertPrivateDirectory(
        string $directory,
        string $description
    ): void {
        clearstatcache(true, $directory);

        if (is_link($directory) || !is_dir($directory)) {
            throw new RuntimeException($description . ' is not a real directory.');
        }

        $owner = fileowner($directory);
        $permissions = fileperms($directory);

        if (
            $owner === false ||
            $owner !== $this->ownerUid ||
            $permissions === false ||
            ($permissions & 0077) !== 0 ||
            ($permissions & 0700) !== 0700 ||
            !is_writable($directory)
        ) {
            throw new RuntimeException(
                $description . ' must be owned by the PHP runtime user and have private 0700 permissions.'
            );
        }
    }

    private function assertPrivateFile(string $file): void
    {
        clearstatcache(true, $file);

        $owner = fileowner($file);
        $permissions = fileperms($file);

        if (
            is_link($file) ||
            !is_file($file) ||
            $owner === false ||
            $owner !== $this->ownerUid ||
            $permissions === false ||
            ($permissions & 0077) !== 0 ||
            ($permissions & 0600) !== 0600
        ) {
            throw new RuntimeException(
                'Storage file ownership or permissions are not private.'
            );
        }
    }

    /**
     * @param list<string> $segments
     */
    private function ensureDirectory(array $segments): string
    {
        $current = $this->root;

        foreach ($segments as $segment) {
            $next = $current . DIRECTORY_SEPARATOR . $segment;

            if (is_link($next)) {
                throw new RuntimeException('Storage path contains a symlink.');
            }

            if (!is_dir($next)) {
                if (file_exists($next) || !mkdir($next, 0700)) {
                    throw new RuntimeException('Cannot create storage directory.');
                }

                if (!chmod($next, 0700)) {
                    throw new RuntimeException(
                        'Cannot secure storage directory permissions.'
                    );
                }
            }

            $real = realpath($next);

            if (
                $real === false ||
                !str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)
            ) {
                throw new RuntimeException(
                    'Storage path escapes configured root.'
                );
            }

            $this->assertPrivateDirectory($real, 'Storage directory');
            $current = $real;
        }

        return $current;
    }

    /**
     * @param list<string> $segments
     */
    private function resolveExistingDirectory(array $segments): ?string
    {
        $current = $this->root;

        foreach ($segments as $segment) {
            $next = $current . DIRECTORY_SEPARATOR . $segment;

            if (is_link($next)) {
                throw new RuntimeException('Storage path contains a symlink.');
            }

            if (!is_dir($next)) {
                return null;
            }

            $real = realpath($next);

            if (
                $real === false ||
                !str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)
            ) {
                throw new RuntimeException(
                    'Storage path escapes configured root.'
                );
            }

            $this->assertPrivateDirectory($real, 'Storage directory');
            $current = $real;
        }

        return $current;
    }
}