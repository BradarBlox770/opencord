<?php
declare(strict_types=1);

$publicRoot = __DIR__ . '/public';
chdir($publicRoot);

$method = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH) ?: '/';

// Do not log request bodies or query strings: they may contain passwords,
// authorization tokens, invite codes, and other private information.
error_log(sprintf('[%s] %s %s', date('H:i:s'), $method, $path));

$file = $publicRoot . $path;
if (
    $path !== '/' &&
    !str_contains($path, "\0") &&
    !str_contains($path, '..') &&
    is_file($file)
) {
    return false;
}

require $publicRoot . '/index.php';
