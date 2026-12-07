<?php
declare(strict_types=1);

namespace opencord;

use InvalidArgumentException;
use RuntimeException;

final class MediaStorage
{
    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    public static function storeDataUri(string $dataUri, string $kind, string $ownerId): string
    {
        $directories = [
            'avatar' => 'avatars',
            'banner' => 'banners',
            'icon' => 'icons',
        ];
        if (!isset($directories[$kind])) {
            throw new InvalidArgumentException('Unsupported image type.');
        }
        if (!preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,([A-Za-z0-9+/=\r\n]+)$#i', $dataUri, $matches)) {
            throw new InvalidArgumentException('Image must be a base64 PNG, JPEG, GIF, or WebP data URI.');
        }

        $bytes = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('Image is empty or exceeds the 8 MB limit.');
        }

        $image = @getimagesizefromstring($bytes);
        $mime = is_array($image) ? (string)($image['mime'] ?? '') : '';
        $extensions = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        ];
        if (!isset($extensions[$mime])) {
            throw new InvalidArgumentException('The uploaded file is not a supported image.');
        }

        $hash = bin2hex(random_bytes(16));
        $directory = OPENCORD_ROOT . '/storage/media/' . $directories[$kind];
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the media directory.');
        }

        $filename = self::safeOwnerId($ownerId) . '_' . $hash . '.' . $extensions[$mime];
        $written = file_put_contents($directory . '/' . $filename, $bytes, LOCK_EX);
        if ($written !== strlen($bytes)) {
            @unlink($directory . '/' . $filename);
            throw new RuntimeException('Could not save the uploaded image.');
        }

        return $hash;
    }

    public static function safeOwnerId(string $ownerId): string
    {
        if (!preg_match('/^[0-9]{1,20}$/', $ownerId)) {
            throw new InvalidArgumentException('Invalid media owner.');
        }
        return $ownerId;
    }
}
