<?php
declare(strict_types=1);

namespace opencord;

final class response
{
    public static function json(array|object|null $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function unauthorized(): never
    {
        self::json(['message' => '401: Unauthorized', 'code' => 0], 401);
    }

    public static function notFound(): never
    {
        self::json(['message' => 'Unknown resource', 'code' => 0], 404);
    }
}
