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

    /** @return array{hash:string,extension:string,format_type:int} */
    public static function storeStickerUpload(array $file, string $guildId): array
    {
        $owner = self::safeOwnerId($guildId);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file((string)$file['tmp_name'])) {
            throw new InvalidArgumentException('A valid sticker file upload is required.');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size < 1 || $size > 512 * 1024) throw new InvalidArgumentException('Sticker files must be at most 512 KB.');
        $bytes = file_get_contents((string)$file['tmp_name']);
        if ($bytes === false || $bytes === '') throw new InvalidArgumentException('Sticker upload is empty.');
        $mime = function_exists('mime_content_type') ? mime_content_type((string)$file['tmp_name']) : '';
        $extension = null; $format = 0;
        if ($mime === 'image/png' && str_contains($bytes, 'acTL')) { $extension = 'apng'; $format = 2; }
        elseif ($mime === 'image/png') { $extension = 'png'; $format = 1; }
        elseif ($mime === 'image/apng') { $extension = 'apng'; $format = 2; }
        elseif ($mime === 'image/gif') { $extension = 'gif'; $format = 4; }
        elseif ($mime === 'application/json' || str_ends_with(strtolower((string)($file['name'] ?? '')), '.json')) {
            $decoded = json_decode($bytes, true);
            if (!is_array($decoded) || !isset($decoded['fr'], $decoded['ip'], $decoded['op'], $decoded['layers'])) throw new InvalidArgumentException('Invalid Lottie sticker JSON.');
            $extension = 'json'; $format = 3;
        }
        if ($extension === null) throw new InvalidArgumentException('Sticker format must be PNG, APNG, GIF, or Lottie JSON.');
        $hash = bin2hex(random_bytes(16));
        $directory = OPENCORD_ROOT . '/storage/media/stickers';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create sticker storage.');
        if (file_put_contents($directory . '/' . $owner . '_' . $hash . '.' . $extension, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException('Could not save sticker file.');
        return ['hash' => $hash, 'extension' => $extension, 'format_type' => $format];
    }

    /** @return array{hash:string,extension:string} */
    public static function storeSoundDataUri(string $dataUri, string $guildId): array
    {
        $owner = self::safeOwnerId($guildId);
        if (!preg_match('#^data:audio/(mpeg|ogg|wav|webm);base64,([A-Za-z0-9+/=\r\n]+)$#i', $dataUri, $matches)) throw new InvalidArgumentException('Sound must be a base64 audio data URI.');
        $bytes = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 512 * 1024) throw new InvalidArgumentException('Sound file is empty or exceeds 512 KB.');
        $extension = match (strtolower($matches[1])) { 'mpeg' => 'mp3', 'ogg' => 'ogg', 'wav' => 'wav', 'webm' => 'webm' };
        $directory = OPENCORD_ROOT . '/storage/media/sounds';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create sound storage.');
        $hash = bin2hex(random_bytes(16));
        if (file_put_contents($directory . '/' . $owner . '_' . $hash . '.' . $extension, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException('Could not save sound file.');
        return ['hash' => $hash, 'extension' => $extension];
    }

    public static function safeOwnerId(string $ownerId): string
    {
        if (!preg_match('/^[0-9]{1,20}$/', $ownerId)) {
            throw new InvalidArgumentException('Invalid media owner.');
        }
        return $ownerId;
    }
}
