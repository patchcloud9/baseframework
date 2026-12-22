<?php

namespace App\Services;

/**
 * Image Upload Service
 *
 * Validates uploaded images (type/size) and stores them with a random
 * filename. Uploads over MAX_STORED_BYTES are recompressed/downscaled
 * with GD until they fit, instead of being rejected outright.
 */
class ImageUploadService
{
    public const MAX_UPLOAD_BYTES = 15 * 1024 * 1024; // 15MB accepted from the client
    public const MAX_STORED_BYTES = 4718592; // 4.5MB written to disk

    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * Validate an upload. Returns an error message, or null if valid.
     */
    public function validate(array $file): ?string
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return 'No image uploaded or upload error occurred';
        }

        if ($file['size'] > self::MAX_UPLOAD_BYTES) {
            return 'File size too large. Maximum 15MB allowed.';
        }

        if (!in_array($this->getMimeType($file['tmp_name']), self::ALLOWED_MIME_TYPES, true)) {
            return 'Invalid file type. Only JPG, PNG, GIF, and WebP images are allowed.';
        }

        return null;
    }

    public function getMimeType(string $tmpName): string|false
    {
        return finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmpName);
    }

    /**
     * Validate, resize to fit under MAX_STORED_BYTES if needed, and move the
     * upload into $uploadDir under a random filename.
     *
     * @return array{filename?: string, path?: string, error?: string}
     */
    public function store(array $file, string $uploadDir, string $filenamePrefix = ''): array
    {
        $error = $this->validate($file);
        if ($error !== null) {
            return ['error' => $error];
        }

        $mimeType = $this->getMimeType($file['tmp_name']);
        $extension = $this->extensionFor($mimeType);
        $safePrefix = preg_replace('/[^A-Za-z0-9_-]+/', '_', $filenamePrefix);
        $prefix = $safePrefix !== '' ? $safePrefix . '_' : '';
        $filename = $prefix . bin2hex(random_bytes(16)) . '.' . $extension;

        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
            return ['error' => 'Failed to create upload directory'];
        }

        $destPath = rtrim($uploadDir, '/\\') . '/' . $filename;

        $data = $file['size'] > self::MAX_STORED_BYTES
            ? $this->compressToFit($file['tmp_name'], $mimeType, self::MAX_STORED_BYTES)
            : file_get_contents($file['tmp_name']);

        if ($data === false || $data === '' || file_put_contents($destPath, $data) === false) {
            return ['error' => 'Failed to save uploaded file'];
        }

        return ['filename' => $filename, 'path' => $destPath];
    }

    private function extensionFor(string $mimeType): string
    {
        return match ($mimeType) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    /**
     * @return \GdImage|false
     */
    private function loadImage(string $path, string $mimeType)
    {
        return match ($mimeType) {
            'image/png' => @imagecreatefrompng($path),
            'image/gif' => @imagecreatefromgif($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => @imagecreatefromjpeg($path),
        };
    }

    private function compressToFit(string $tmpPath, string $mimeType, int $maxBytes): string
    {
        $image = $this->loadImage($tmpPath, $mimeType);
        if ($image === false) {
            // GD couldn't decode it (e.g. extension missing); store the original rather than losing the upload.
            return (string) file_get_contents($tmpPath);
        }

        $quality = 85;
        $scale = 1.0;
        $data = $this->encodeImage($image, $mimeType, $quality, $scale);

        $attempts = 0;
        // PNG/GIF are lossless, so quality has no effect on them — only downscaling shrinks those.
        while (strlen($data) > $maxBytes && $attempts < 12 && $scale > 0.05) {
            if (in_array($mimeType, ['image/jpeg', 'image/jpg', 'image/webp'], true) && $quality > 35) {
                $quality -= 10;
            } else {
                $scale *= 0.85;
            }
            $data = $this->encodeImage($image, $mimeType, $quality, $scale);
            $attempts++;
        }

        imagedestroy($image);

        return $data;
    }

    /**
     * @param \GdImage $image
     */
    private function encodeImage($image, string $mimeType, int $quality, float $scale): string
    {
        $resized = $image;
        if ($scale < 1.0) {
            $width = max(1, (int) round(imagesx($image) * $scale));
            $height = max(1, (int) round(imagesy($image) * $scale));
            $resized = imagescale($image, $width, $height, IMG_BICUBIC);
        }

        ob_start();
        switch ($mimeType) {
            case 'image/png':
                imagesavealpha($resized, true);
                imagepng($resized, null, 6);
                break;
            case 'image/gif':
                imagegif($resized);
                break;
            case 'image/webp':
                imagewebp($resized, null, $quality);
                break;
            default:
                imagejpeg($resized, null, $quality);
        }
        $data = (string) ob_get_clean();

        if ($resized !== $image) {
            imagedestroy($resized);
        }

        return $data;
    }
}
