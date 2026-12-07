<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$htmlPath = OPENCORD_ROOT . '/app/index.html';
if (!is_file($htmlPath) || !is_readable($htmlPath)) {
    oc_error_page(404);
}

$host = $_SERVER['HTTP_HOST'] ?? (string)oc_env('APP_URL', 'http://localhost');
if (!isset($_SERVER['HTTP_HOST'])) {
    $host = (string)(parse_url($host, PHP_URL_HOST) ?: 'localhost');
}
if (!preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) {
    http_response_code(400);
    exit('Invalid host header.');
}

$isHttps = oc_is_https_request();
$apiProtocol = $isHttps ? 'https:' : 'http:';
$gatewayProtocol = $isHttps ? 'wss://' : 'ws://';

$html = file_get_contents($htmlPath);
if ($html === false) {
    oc_error_page(500);
}

$hostEscaped = htmlspecialchars($host, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$html = str_replace('__OPENCORD_HOST__', $hostEscaped, $html);


// The downloaded client snapshot was built for Discord's HTTPS production site.
// Adapt its protocol settings to the actual local host so HTTP development works.
$html = preg_replace('/("API_PROTOCOL"\s*:\s*)"https:"/', '$1"' . $apiProtocol . '"', $html, 1) ?? $html;
$gatewayUrl = (string)oc_env('GATEWAY_URL', $gatewayProtocol . $host . '/gateway');
$gatewayUrlJson = json_encode($gatewayUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($gatewayUrlJson === false) {
    http_response_code(500);
    exit('Invalid Gateway URL configuration.');
}
$html = preg_replace_callback(
    '/("GATEWAY_ENDPOINT"\s*:\s*)"[^"]*"/',
    static fn (array $match): string => $match[1] . $gatewayUrlJson,
    $html,
    1
) ?? $html;

// The downloaded client snapshot was built for Discord's HTTPS production site.
// Adapt its protocol settings to the actual local host so HTTP development works.
$html = preg_replace('/("API_PROTOCOL"\s*:\s*)"https:"/', '$1"' . $apiProtocol . '"', $html, 1) ?? $html;
$html = preg_replace('/("GATEWAY_ENDPOINT"\s*:\s*)"wss:\/\//', '$1"' . $gatewayProtocol, $html, 1) ?? $html;

// This script was injected by Cloudflare when the source HTML was captured.
// It is unrelated to the client and attempts to load an unavailable challenge asset.
$html = preg_replace_callback(
    '/<script\b[^>]*>.*?<\/script>/is',
    static fn (array $match): string => str_contains($match[0], 'window.__CF$cv$params') ? '' : $match[0],
    $html
) ?? $html;

$appName = htmlspecialchars((string)oc_env('APP_NAME', 'OpenCord'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$html = preg_replace('/<title>.*?<\/title>/is', '<title>' . $appName . '</title>', $html, 1) ?? $html;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $html;
