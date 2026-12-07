<?php
declare(strict_types=1);

if (!defined('OPENCORD_ROOT')) {
    define('OPENCORD_ROOT', __DIR__);
}

if (!function_exists('oc_dotenv_values')) {
    /**
     * Read the small, conventional KEY=value format used by OpenCord's .env.
     * This deliberately does not depend on Composer so the web client can be
     * rendered even when PHP extensions or database dependencies are absent.
     *
     * @return array<string, string>
     */
    function oc_dotenv_values(): array
    {
        static $values = null;
        if ($values !== null) {
            return $values;
        }

        $values = [];
        $file = OPENCORD_ROOT . '/.env';
        if (!is_file($file) || !is_readable($file)) {
            return $values;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return $values;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $separator = strpos($line, '=');
            if ($separator === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));
            if (!preg_match('/^[A-Z_][A-Z0-9_]*$/i', $key)) {
                continue;
            }

            $value = trim(substr($line, $separator + 1));
            if (strlen($value) >= 2) {
                $quote = $value[0];
                if (($quote === '"' || $quote === "'") && $value[strlen($value) - 1] === $quote) {
                    $value = substr($value, 1, -1);
                    if ($quote === '"') {
                        $value = stripcslashes($value);
                    }
                } else {
                    $comment = strpos($value, ' #');
                    if ($comment !== false) {
                        $value = rtrim(substr($value, 0, $comment));
                    }
                }
            }
            $values[$key] = $value;
        }

        return $values;
    }
}

if (!function_exists('oc_env')) {
    function oc_env(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }
        $processValue = getenv($key);
        if ($processValue !== false) {
            return $processValue;
        }
        $fileValues = oc_dotenv_values();
        return array_key_exists($key, $fileValues) ? $fileValues[$key] : $default;
    }
}

if (!function_exists('oc_is_https_request')) {
    function oc_is_https_request(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
            return true;
        }

        // Forwarded headers are user-controlled unless the deployment explicitly
        // marks its reverse proxy as trusted.
        if (filter_var(oc_env('TRUST_PROXY', 'false'), FILTER_VALIDATE_BOOL)) {
            $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
            return $forwardedProto === 'https';
        }
        return false;
    }
}

if (!function_exists('oc_error_page')) {
    function oc_error_page(int $status): never
    {
        http_response_code($status);
        $file = OPENCORD_ROOT . '/public/error/' . $status . '.html';
        if (!is_file($file)) {
            $file = OPENCORD_ROOT . '/public/error/500.html';
        }
        header('Content-Type: text/html; charset=utf-8');
        if (is_file($file)) {
            readfile($file);
        } else {
            echo htmlspecialchars((string)oc_env('APP_NAME', 'OpenCord'), ENT_QUOTES, 'UTF-8') . ' error';
        }
        exit;
    }
}
