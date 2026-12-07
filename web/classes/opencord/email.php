<?php
declare(strict_types=1);

namespace opencord;

final class email
{
    public static function send(string $to, string $subject, string $message): bool
    {
        $from = (string)($_ENV['MAIL_FROM_ADDRESS'] ?? 'noreply@localhost');
        $name = (string)($_ENV['MAIL_FROM_NAME'] ?? 'OpenCord');
        $headers = [
            'From: ' . mb_encode_mimeheader($name) . ' <' . $from . '>',
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: OpenCord'
        ];
        return mail($to, $subject, $message, implode("\r\n", $headers));
    }
}
