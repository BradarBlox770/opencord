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
            $host = $bucket . '.' . $host;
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

    /**
     * Check that the browser completed its direct upload before the backend
     * associates the object with a message.
     */
    public static function objectExists(string $key, int $expectedSize): bool
    {
        [$url, $headers] = self::signedObjectRequest('HEAD', $key);
        $handle = curl_init($url);
        if ($handle === false) throw new RuntimeException('Could not initialize the S3 request.');
        curl_setopt_array($handle, [
            CURLOPT_NOBODY => true,
            CURLOPT_CUSTOMREQUEST => 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $length = defined('CURLINFO_CONTENT_LENGTH_DOWNLOAD_T')
            ? (int)curl_getinfo($handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T)
            : (int)curl_getinfo($handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $error = curl_error($handle);
        curl_close($handle);
        if ($result === false) throw new RuntimeException('S3 object verification failed: ' . $error);
        if ($status === 404) return false;
        if ($status !== 200) throw new RuntimeException('S3 object verification returned HTTP ' . $status . '.');
        return $expectedSize > 0 && $length === $expectedSize;
    }

    /** Delete a stored object. A missing object is treated as already deleted. */
    public static function deleteObject(string $key): void
    {
        [$url, $headers] = self::signedObjectRequest('DELETE', $key);
        $handle = curl_init($url);
        if ($handle === false) throw new RuntimeException('Could not initialize the S3 request.');
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($result === false) throw new RuntimeException('S3 object deletion failed: ' . $error);
        if (!in_array($status, [200, 202, 204, 404], true)) {
            throw new RuntimeException('S3 object deletion returned HTTP ' . $status . '.');
        }
    }

    /** @return array{0:string,1:array<int,string>} */
    private static function signedObjectRequest(string $method, string $key): array
    {
        if (!self::configured()) throw new RuntimeException('S3 storage is not configured.');
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for S3 object verification and deletion.');
        if ($key === '' || strlen($key) > 768 || str_contains($key, "\0")
            || preg_match('#(^|/)\.\.?(/|$)#', $key)) {
            throw new RuntimeException('Invalid S3 object key.');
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
            $host .= '';
            $canonicalPath = $prefix . '/' . rawurlencode($bucket) . '/' . self::encodeKey($key);
        } else {
            $host = $bucket . '.' . $host;
            $canonicalPath = $prefix . '/' . self::encodeKey($key);
        }
        $canonicalPath = preg_replace('#/+#', '/', $canonicalPath) ?: '/';
        $now = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $payloadHash = 'UNSIGNED-PAYLOAD';
        $canonicalHeaders = 'host:' . $host . "\n"
            . 'x-amz-content-sha256:' . $payloadHash . "\n"
            . 'x-amz-date:' . $now . "\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = $method . "\n" . $canonicalPath . "\n\n"
            . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $stringToSign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . (string)\oc_env('S3_SECRET_KEY', ''), true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $credential = (string)\oc_env('S3_ACCESS_KEY', '') . '/' . $scope;
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $credential
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $url = $endpoint['scheme'] . '://' . $host . $canonicalPath;
        return [$url, [
            'Host: ' . $host,
            'x-amz-content-sha256: ' . $payloadHash,
            'x-amz-date: ' . $now,
            'Authorization: ' . $authorization,
        ]];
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
