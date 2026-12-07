<?php
declare(strict_types=1);

namespace opencord;

use RuntimeException;

final class S3Storage
{
    public static function configured(): bool
    {
        return trim((string)\oc_env('S3_ENDPOINT', '')) !== ''
            && trim((string)\oc_env('S3_BUCKET', '')) !== ''
            && trim((string)\oc_env('S3_ACCESS_KEY', '')) !== ''
            && trim((string)\oc_env('S3_SECRET_KEY', '')) !== '';
    }

    /** @return array{url:string,key:string,public_url:string} */
    public static function presignPut(string $key, string $contentType, int $expires = 900): array
    {
        if (!self::configured()) {
            throw new RuntimeException('S3 storage is not configured. Set S3_ENDPOINT, S3_BUCKET, S3_ACCESS_KEY, and S3_SECRET_KEY.');
        }
        $endpoint = parse_url(rtrim((string)\oc_env('S3_ENDPOINT', ''), '/'));
        if (!$endpoint || empty($endpoint['scheme']) || empty($endpoint['host']) || !in_array($endpoint['scheme'], ['http', 'https'], true)) {
            throw new RuntimeException('S3_ENDPOINT must be a valid HTTP or HTTPS endpoint.');
        }

        $region = trim((string)\oc_env('S3_REGION', 'us-east-1')) ?: 'us-east-1';
        $bucket = trim((string)\oc_env('S3_BUCKET', ''));
        $pathStyle = filter_var(\oc_env('S3_PATH_STYLE', 'true'), FILTER_VALIDATE_BOOL);
        $host = strtolower($endpoint['host']) . (isset($endpoint['port']) ? ':' . $endpoint['port'] : '');
        $prefix = rtrim((string)($endpoint['path'] ?? ''), '/');
        if ($pathStyle) {
            $canonicalPath = $prefix . '/' . rawurlencode($bucket) . '/' . self::encodeKey($key);
            $publicPath = $canonicalPath;
        } else {
            $host = rawurlencode($bucket) . '.' . $host;
            $canonicalPath = $prefix . '/' . self::encodeKey($key);
            $publicPath = $canonicalPath;
        }

        $now = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => (string)\oc_env('S3_ACCESS_KEY', '') . '/' . $scope,
            'X-Amz-Date' => $now,
            'X-Amz-Expires' => (string)max(60, min(3600, $expires)),
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $canonicalQuery = self::canonicalQuery($query);
        $canonicalRequest = "PUT\n{$canonicalPath}\n{$canonicalQuery}\nhost:{$host}\n\nhost\nUNSIGNED-PAYLOAD";
        $stringToSign = "AWS4-HMAC-SHA256\n{$now}\n{$scope}\n" . hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . (string)\oc_env('S3_SECRET_KEY', ''), true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $query['X-Amz-Signature'] = hash_hmac('sha256', $stringToSign, $signingKey);

        $scheme = $endpoint['scheme'];
        $url = $scheme . '://' . $host . $canonicalPath . '?' . self::canonicalQuery($query);
        $publicBase = rtrim((string)\oc_env('S3_PUBLIC_URL', ''), '/');
        $publicUrl = $publicBase !== ''
            ? $publicBase . '/' . self::encodeKey($key)
            : $scheme . '://' . $host . $publicPath;

        return ['url' => $url, 'key' => $key, 'public_url' => $publicUrl];
    }

    private static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
    }

    private static function canonicalQuery(array $query): string
    {
        ksort($query);
        $parts = [];
        foreach ($query as $name => $value) {
            $parts[] = rawurlencode((string)$name) . '=' . rawurlencode((string)$value);
        }
        return implode('&', $parts);
    }
}
