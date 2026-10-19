<?php
declare(strict_types=1);

namespace App\Controller\Api;

use Cake\Log\Log;

trait ArticleImageUploadTrait
{
    protected function processImageUpload(string $directoryName, ?callable $onUploaded = null)
    {
        $file = $this->request->getUploadedFile('image');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->respondError('Chọn ảnh hợp lệ để tải lên.', 422);
        }
        if ($file->getSize() > 8_388_608) {
            return $this->respondError('Dung lượng mỗi ảnh không được vượt quá 8 MB.', 422);
        }

        $sourcePath = $file->getStream()->getMetadata('uri');
        if (!is_string($sourcePath) || !is_file($sourcePath)) {
            return $this->respondError('Không thể đọc tệp ảnh đã tải lên.', 422);
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath);
        $imageInfo = @getimagesize($sourcePath);
        $supportedTypes = [
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/png' => IMAGETYPE_PNG,
            'image/gif' => IMAGETYPE_GIF,
            'image/webp' => IMAGETYPE_WEBP,
        ];
        if (!is_array($imageInfo) || !isset($supportedTypes[$mimeType]) || $imageInfo[2] !== $supportedTypes[$mimeType]) {
            return $this->respondError('Chỉ chấp nhận ảnh JPEG, PNG, GIF hoặc WebP hợp lệ.', 422);
        }

        [$width, $height] = $imageInfo;
        if ($width < 1 || $height < 1 || $width * $height > 16_000_000) {
            return $this->respondError('Kích thước ảnh vượt quá giới hạn cho phép.', 422);
        }
        if (!function_exists('imagewebp')) {
            Log::error('GD WebP support is unavailable; rebuild backend image with libwebp-dev.');
            return $this->respondError('Máy chủ chưa sẵn sàng xử lý ảnh WebP. Vui lòng thử lại sau khi khởi động lại dịch vụ.', 503);
        }

        $source = match ($mimeType) {
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/png' => @imagecreatefrompng($sourcePath),
            'image/gif' => @imagecreatefromgif($sourcePath),
            'image/webp' => @imagecreatefromwebp($sourcePath),
        };
        if (!$source instanceof \GdImage) {
            return $this->respondError('Không thể giải mã ảnh đã chọn.', 422);
        }

        $scale = min(1, 1920 / max($width, $height));
        $outputWidth = max(1, (int)round($width * $scale));
        $outputHeight = max(1, (int)round($height * $scale));
        $output = imagecreatetruecolor($outputWidth, $outputHeight);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        $transparent = imagecolorallocatealpha($output, 0, 0, 0, 127);
        imagefill($output, 0, 0, $transparent);
        imagecopyresampled($output, $source, 0, 0, 0, 0, $outputWidth, $outputHeight, $width, $height);

        $directory = ROOT . DIRECTORY_SEPARATOR . 'webroot' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $directoryName;
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            imagedestroy($source);
            imagedestroy($output);
            Log::error('Unable to create image upload directory: ' . $directory);
            return $this->respondError('Không thể lưu ảnh trên máy chủ.', 500);
        }

        $filename = bin2hex(random_bytes(16)) . '.webp';
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        $temporaryDestination = $destination . '.tmp';
        $saved = @imagewebp($output, $temporaryDestination, 82);
        imagedestroy($source);
        imagedestroy($output);

        if (!$saved || !rename($temporaryDestination, $destination)) {
            if (is_file($temporaryDestination)) {
                unlink($temporaryDestination);
            }
            Log::error('Unable to convert or save uploaded image.');
            return $this->respondError('Không thể chuyển đổi hoặc lưu ảnh. Vui lòng thử lại.', 500);
        }

        $imageUrl = '/uploads/' . $directoryName . '/' . $filename;
        if ($onUploaded !== null) {
            return $onUploaded($imageUrl, $destination);
        }

        return $this->respond(['image_url' => $imageUrl], 201);
    }
}
