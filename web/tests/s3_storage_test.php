<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../classes/opencord/S3Storage.php';

use opencord\S3Storage;

$_ENV['S3_ENDPOINT'] = 'https://s3.example.test';
$_ENV['S3_REGION'] = 'us-east-1';
$_ENV['S3_BUCKET'] = 'opencord-test';
$_ENV['S3_ACCESS_KEY'] = 'TESTACCESS';
$_ENV['S3_SECRET_KEY'] = 'test-secret-key';
$_ENV['S3_PATH_STYLE'] = 'true';
$_ENV['S3_PUBLIC_URL'] = 'https://cdn.example.test/media';

if (!S3Storage::configured()) throw new RuntimeException('S3 configuration was not detected.');
$result = S3Storage::presignPut('uploads/42/99/folder/a b.png', 'image/png', 900);
$parts = parse_url($result['url']);
parse_str((string)($parts['query'] ?? ''), $query);
$signature = (string)($query['X-Amz-Signature'] ?? '');
unset($query['X-Amz-Signature']);
ksort($query);
$canonicalQuery = [];
foreach ($query as $name => $value) $canonicalQuery[] = rawurlencode((string)$name) . '=' . rawurlencode((string)$value);
$host = (string)$parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
$canonicalRequest = "PUT\n" . $parts['path'] . "\n" . implode('&', $canonicalQuery) . "\nhost:" . $host . "\n\nhost\nUNSIGNED-PAYLOAD";
$credential = explode('/', (string)$query['X-Amz-Credential']);
$scope = implode('/', array_slice($credential, 1));
$stringToSign = "AWS4-HMAC-SHA256\n" . $query['X-Amz-Date'] . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
$dateKey = hash_hmac('sha256', $credential[1], 'AWS4test-secret-key', true);
$regionKey = hash_hmac('sha256', $credential[2], $dateKey, true);
$serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
$signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
$expected = hash_hmac('sha256', $stringToSign, $signingKey);
if (!hash_equals($expected, $signature)) throw new RuntimeException('Generated S3 signature did not validate.');
if (!str_contains($result['public_url'], 'https://cdn.example.test/media/uploads/42/99/folder/a%20b.png')) {
    throw new RuntimeException('Public media URL did not preserve the encoded object key.');
}
echo "S3 presigned upload signature test passed\n";
