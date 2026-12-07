<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($requestPath, '/assets/')) {
    $relativePath = rawurldecode(substr($requestPath, 8));

    // Only allow safe, flat asset filenames.
    if (
        !preg_match('/^[a-zA-Z0-9._-]+\.(js|css|wasm|json|svg|png|jpg|jpeg|webp|gif|woff2?|ttf|otf)$/i', $relativePath)
    ) {
        http_response_code(404);
        exit;
    }

    $assetRoot = $projectRoot . '/assets';
    $assetPath = $assetRoot . '/' . $relativePath;

    if (!is_dir($assetRoot)) {
        mkdir($assetRoot, 0755, true);
    }

    // Download missing assets from Discord.
    if (!is_file($assetPath)) {
        if (!function_exists('curl_init')) {
            http_response_code(503);
            exit('Asset downloader requires PHP cURL.');
        }

        $lock = fopen($assetPath . '.lock', 'c');

        if (!$lock || !flock($lock, LOCK_EX)) {
            http_response_code(503);
            exit('Asset download lock failed.');
        }

        // Another request may have downloaded it already.
        if (!is_file($assetPath)) {
            $url = 'https://discord.com/assets/' . rawurlencode($relativePath);
            $temporary = tempnam($assetRoot, '.asset-');
            $output = $temporary ? fopen($temporary, 'wb') : false;

            if (!$output) {
                flock($lock, LOCK_UN);
                fclose($lock);
                http_response_code(500);
                exit('Cannot create asset cache.');
            }

            $size = 0;
            $maxSize = 25 * 1024 * 1024;

            $ch = curl_init($url);

            curl_setopt_array($ch, [
                CURLOPT_FILE => $output,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'Mozilla/5.0 OpenCord Asset Loader',
                CURLOPT_WRITEFUNCTION => static function ($ch, $data) use (&$size, $maxSize, $output) {
                    $length = strlen($data);
                    $size += $length;

                    if ($size > $maxSize) {
                        return 0;
                    }

                    return fwrite($output, $data);
                }
            ]);

            $success = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';

            curl_close($ch);
            fclose($output);

            $valid = $success !== false
                && $status === 200
                && $size > 0
                && !str_contains(strtolower($contentType), 'text/html')
                && $size <= $maxSize;

            if ($valid) {
                rename($temporary, $assetPath);
            } else {
                @unlink($temporary);
                error_log("OpenCord asset download failed: $relativePath (HTTP $status)");
            }
        }

        flock($lock, LOCK_UN);
        fclose($lock);
        @unlink($assetPath . '.lock');
    }

    if (!is_file($assetPath)) {
        http_response_code(404);
        exit;
    }

    $mimeTypes = [
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'wasm' => 'application/wasm',
        'json' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/icon',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf'
    ];

    $extension = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));

    header('Content-Type: ' . ($mimeTypes[$extension] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($assetPath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=31536000, immutable');

    readfile($assetPath);
    exit;
}


/*
 * Serve the hashed client bundles without exposing project files outside the
 * asset directory. The client assets are immutable and content-hashed.
 */
if (str_starts_with($requestPath, '/assets/')) {
    $relativePath = rawurldecode(substr($requestPath, strlen('/assets/')));

    if (
        $relativePath === '' ||
        str_contains($relativePath, "\0") ||
        str_contains($relativePath, '..') ||
        str_contains($relativePath, '\\')
    ) {
        http_response_code(404);
        exit;
    }

    $assetRoot = realpath($projectRoot . '/assets');
    $assetPath = $assetRoot === false ? false : realpath($assetRoot . DIRECTORY_SEPARATOR . $relativePath);

    if (
        $assetRoot === false ||
        $assetPath === false ||
        !str_starts_with($assetPath, $assetRoot . DIRECTORY_SEPARATOR) ||
        !is_file($assetPath)
    ) {
        http_response_code(404);
        exit;
    }

    $mimeTypes = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'wasm' => 'application/wasm'
    ];

    $extension = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
    $contentType = $mimeTypes[$extension] ?? (function_exists('mime_content_type') ? mime_content_type($assetPath) : false);

    header('Content-Type: ' . ($contentType ?: 'application/octet-stream'));
    header('Content-Length: ' . (string)filesize($assetPath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($assetPath);
    exit;
}

// The web application shell is static. It must remain available if MariaDB,
// PDO MySQL, or Composer's backend dependencies are not ready yet.
if ($requestPath === '/') {
    header('Location: /app', true, 302);
    exit;
}

$isAppPage = preg_match(
    '#^/(?:app/?|login/?|register/?|channels(?:/.*)?|settings(?:/.*)?|guilds(?:/.*)?|invite(?:/.*)?|invite-with-guild-onboarding(?:/.*)?)$#',
    $requestPath
) === 1;

if ($isAppPage) {
    require $projectRoot . '/app.php';
    exit;
}

if (!str_starts_with($requestPath, '/api/')) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    readfile($projectRoot . '/public/error/404.html');
    exit;
}

// The stock client requests experiment assignments before authentication.
// OpenCord has no experiment platform, so return a valid empty assignment set
// without making the login page depend on MariaDB.
if ($requestPath === '/api/v9/experiments' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'fingerprint' => null,
        'assignments' => [],
        'guild_experiments' => [],
        'installation' => null
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

// Analytics are intentionally disabled for this private host. Accept the
// client's telemetry beacon without storing request payloads or identifiers.
if ($requestPath === '/api/v9/science' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    http_response_code(204);
    exit;
}

require_once $projectRoot . '/init.php';

global $db;
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
$ban = $db->table('ip_bans')->where('ip_address', $clientIp)->first();
if ($ban) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => 'Access denied.', 'code' => 0]);
    exit;
}

$router = new \opencord\router();
$registerApiRoutes = require $projectRoot . '/routes/apihandler.php';
$registerAccountRoutes = require $projectRoot . '/routes/accounthandler.php';
$registerApiRoutes($router);
$registerAccountRoutes($router);
$router->dispatch();
