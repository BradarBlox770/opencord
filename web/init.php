<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$isApiRequest = str_starts_with(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/api/');

set_exception_handler(static function (Throwable $e) use ($isApiRequest): void {
    error_log('OpenCord uncaught exception: ' . (string)$e);

    if (filter_var(oc_env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOL)) {
        http_response_code(500);
        header('Content-Type: ' . ($isApiRequest ? 'application/json' : 'text/plain') . '; charset=utf-8');
        echo $isApiRequest
            ? json_encode(['message' => $e->getMessage(), 'code' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (string)$e;
        return;
    }

    if ($isApiRequest) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['message' => 'OpenCord backend is unavailable. Check the PHP extensions and database connection.', 'code' => 0]);
        return;
    }

    oc_error_page(500);
});

$autoload = OPENCORD_ROOT . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('Composer dependencies are missing. Run: composer install');
}
require_once $autoload;

if (is_file(OPENCORD_ROOT . '/.env') && class_exists(\Dotenv\Dotenv::class)) {
    \Dotenv\Dotenv::createImmutable(OPENCORD_ROOT)->safeLoad();
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name((string)oc_env('SESSION_NAME', 'oc_session'));
    session_set_cookie_params([
        'lifetime' => (int)oc_env('SESSION_LIFETIME', 0),
        'path' => '/',
        'secure' => filter_var(oc_env('SESSION_SECURE', oc_is_https_request() ? 'true' : 'false'), FILTER_VALIDATE_BOOL),
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

$missingExtensions = [];
foreach (['pdo_mysql', 'mbstring'] as $requiredExtension) {
    if (!extension_loaded($requiredExtension)) {
        $missingExtensions[] = $requiredExtension;
    }
}
if ($missingExtensions) {
    throw new RuntimeException('Missing required PHP extension(s): ' . implode(', ', $missingExtensions) . '.');
}

$db = null;
$currentuser = null;

$config = [
    'driver' => 'mysql',
    'host' => (string)oc_env('DB_HOST', '127.0.0.1'),
    'database' => (string)oc_env('DB_DATABASE', 'opencord'),
    'username' => (string)oc_env('DB_USERNAME', 'root'),
    'password' => (string)oc_env('DB_PASSWORD', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => ''
];

$port = (int)oc_env('DB_PORT', 3306);
if ($port !== 3306) {
    $config['port'] = $port;
}

try {
    $connection = new \Pixie\Connection('mysql', $config);
    $db = new \Pixie\QueryBuilder\QueryBuilderHandler($connection);

    $userId = $_SESSION['user_id'] ?? null;
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($authorization !== '') {
        $token = preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
            ? trim($matches[1])
            : trim($authorization);
        $tokenHash = hash('sha256', $token);
        $tokenRow = $db->table('auth_tokens')->where('token_hash', $tokenHash)->first();
        if ($tokenRow && (empty($tokenRow->expires_at) || strtotime((string)$tokenRow->expires_at) > time())) {
            $userId = $tokenRow->user_id;
        }
    }

    if ($userId !== null) {
        $currentuser = $db->table('users')->where('id', $userId)->first();
        if (!$currentuser || (int)$currentuser->disabled === 1) {
            $currentuser = null;
            unset($_SESSION['user_id']);
        }
    }
} catch (Throwable $e) {
    error_log('OpenCord database initialization failed: ' . $e->getMessage());
    throw new RuntimeException('Could not connect to the OpenCord database. Check DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, and DB_PASSWORD.', 0, $e);
}
