<?php
// includes/s3_client.php
// Minimal AWS S3 client (Signature Version 4 over cURL) used for product-image
// storage. Only PutObject and DeleteObject are needed; keeping this
// dependency-free avoids adding Composer or a large SDK bundle to the LAMP app.
//
// Environment variables:
//   AWS_S3_BUCKET                   Bucket name. When unset, uploads stay on local disk.
//   AWS_REGION / AWS_DEFAULT_REGION Bucket region (default: ap-southeast-1).
//   ASSET_BASE_URL                  Public base URL that maps to the bucket root,
//                                   e.g. https://dxxxx.cloudfront.net
//                                   (default: https://<bucket>.s3.<region>.amazonaws.com).
//   AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY / AWS_SESSION_TOKEN
//                                   Explicit credentials (optional; local dev/MinIO).
//   AWS_CONTAINER_CREDENTIALS_RELATIVE_URI / _FULL_URI
//                                   ECS / App Runner task credentials (optional).
//   AWS_EC2_METADATA_DISABLED=true  Skip the EC2 instance-profile lookup.
//   AWS_S3_ENDPOINT                 Custom S3-compatible endpoint (MinIO/LocalStack).
//   AWS_S3_FORCE_PATH_STYLE=1       Use /bucket/key URLs on AWS as well.

/**
 * Read and trim an environment variable.
 */
function s3_env(string $name): string
{
    $value = getenv($name);
    return is_string($value) ? trim($value) : '';
}

/**
 * Configured bucket name, or null when S3 storage is disabled.
 */
function s3_bucket(): ?string
{
    $bucket = s3_env('AWS_S3_BUCKET');
    return $bucket !== '' ? $bucket : null;
}

function s3_is_configured(): bool
{
    return s3_bucket() !== null;
}

function s3_region(): string
{
    $region = s3_env('AWS_REGION');
    if ($region === '') {
        $region = s3_env('AWS_DEFAULT_REGION');
    }
    return $region !== '' ? $region : 'ap-southeast-1';
}

function s3_endpoint(): ?string
{
    $endpoint = s3_env('AWS_S3_ENDPOINT');
    return $endpoint !== '' ? rtrim($endpoint, '/') : null;
}

function s3_uses_path_style(): bool
{
    if (s3_endpoint() !== null || s3_env('AWS_S3_FORCE_PATH_STYLE') === '1') {
        return true;
    }
    // Virtual-hosted HTTPS does not match *.s3.amazonaws.com for dotted names.
    $bucket = s3_bucket();
    return $bucket !== null && str_contains($bucket, '.');
}

/**
 * Base URL (no trailing slash) under which objects are publicly reachable.
 */
function s3_public_base_url(): string
{
    $bucket = s3_bucket();
    if ($bucket === null) {
        return '';
    }

    $configured = rtrim(s3_env('ASSET_BASE_URL'), '/');
    if ($configured !== '') {
        return $configured;
    }

    $endpoint = s3_endpoint();
    if ($endpoint !== null) {
        return s3_uses_path_style()
            ? $endpoint . '/' . rawurlencode($bucket)
            : (parse_url($endpoint, PHP_URL_SCHEME) ?: 'https') . '://' . $bucket . '.' . preg_replace('#^https?://#i', '', $endpoint);
    }

    if (s3_uses_path_style()) {
        return 'https://s3.' . s3_region() . '.amazonaws.com/' . rawurlencode($bucket);
    }
    return 'https://' . $bucket . '.s3.' . s3_region() . '.amazonaws.com';
}

/**
 * Public URL for an object key such as `uploads/products/prod_x.webp`.
 */
function s3_public_url(string $key): string
{
    return s3_public_base_url() . '/' . ltrim($key, '/');
}

/**
 * Small cURL wrapper returning [http_status, body, curl_error].
 * Status 0 means the request never got a response.
 */
function s3_http_request(
    string $method,
    string $url,
    array $headers = [],
    ?string $body = null,
    int $connect_timeout = 3,
    int $timeout = 20
): array {
    if (!function_exists('curl_init')) {
        return [0, '', 'PHP cURL extension is unavailable'];
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return [0, '', 'Could not initialise cURL'];
    }

    $options = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => $connect_timeout,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $options);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    return [$status, is_string($response) ? $response : '', $error];
}

/**
 * Decode an IAM/STS credential payload into key/secret/token.
 */
function s3_parse_credentials(string $json): ?array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return null;
    }
    $key    = $data['AccessKeyId'] ?? '';
    $secret = $data['SecretAccessKey'] ?? '';
    if (!is_string($key) || $key === '' || !is_string($secret) || $secret === '') {
        return null;
    }
    $token = isset($data['Token']) && is_string($data['Token']) && $data['Token'] !== ''
        ? $data['Token']
        : null;
    return ['key' => $key, 'secret' => $secret, 'token' => $token];
}

/**
 * Resolve AWS credentials: env vars, ECS task credentials, then EC2 IMDSv2.
 * Cached per PHP request.
 */
function s3_credentials(): ?array
{
    static $resolved = false;
    static $credentials = null;
    if ($resolved) {
        return $credentials;
    }
    $resolved = true;

    // 1. Static environment credentials.
    $key    = s3_env('AWS_ACCESS_KEY_ID');
    $secret = s3_env('AWS_SECRET_ACCESS_KEY');
    if ($key !== '' && $secret !== '') {
        $token = s3_env('AWS_SESSION_TOKEN');
        $credentials = ['key' => $key, 'secret' => $secret, 'token' => $token !== '' ? $token : null];
        return $credentials;
    }

    // 2. ECS / App Runner container credentials endpoint.
    $full = s3_env('AWS_CONTAINER_CREDENTIALS_FULL_URI');
    $rel  = s3_env('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');
    if ($full !== '' || $rel !== '') {
        $url = $full !== '' ? $full : 'http://169.254.170.2' . $rel;
        $headers = [];
        $auth = s3_env('AWS_CONTAINER_AUTHORIZATION_TOKEN');
        if ($auth !== '') {
            $headers[] = 'Authorization: ' . $auth;
        }
        [$status, $body] = s3_http_request('GET', $url, $headers, null, 1, 2);
        if ($status >= 200 && $status < 300) {
            $credentials = s3_parse_credentials($body);
        }
        return $credentials;
    }

    // 3. EC2 instance profile via IMDSv2.
    if (strtolower(s3_env('AWS_EC2_METADATA_DISABLED')) === 'true') {
        return null;
    }

    $token = '';
    [$status, $body] = s3_http_request(
        'PUT',
        'http://169.254.169.254/latest/api/token',
        ['X-aws-ec2-metadata-token-ttl-seconds: 21600'],
        '',
        1,
        2
    );
    if ($status >= 200 && $status < 300) {
        $token = trim($body);
    }

    $md_headers = $token !== '' ? ['X-aws-ec2-metadata-token: ' . $token] : [];
    [$status, $body] = s3_http_request(
        'GET',
        'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
        $md_headers,
        null,
        1,
        2
    );
    if ($status < 200 || $status >= 300 || trim($body) === '') {
        return null;
    }
    $role = trim(explode("\n", trim($body))[0]);

    [$status, $body] = s3_http_request(
        'GET',
        'http://169.254.169.254/latest/meta-data/iam/security-credentials/' . rawurlencode($role),
        $md_headers,
        null,
        1,
        2
    );
    if ($status >= 200 && $status < 300) {
        $credentials = s3_parse_credentials($body);
    }
    return $credentials;
}

/**
 * RFC 3986 encode an object key path, keeping the `/` separators.
 */
function s3_encode_key(string $key): string
{
    return implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
}

/**
 * Send a signed S3 request. Returns [bool ok, int status, string response/error].
 */
function s3_send(string $method, string $key, ?string $body, array $extra_headers): array
{
    $bucket = s3_bucket();
    if ($bucket === null) {
        return [false, 0, 'AWS_S3_BUCKET is not configured'];
    }
    $credentials = s3_credentials();
    if ($credentials === null) {
        return [false, 0, 'No AWS credentials available (set AWS_ACCESS_KEY_ID/SECRET or attach an instance role)'];
    }

    $region = s3_region();
    $endpoint = s3_endpoint();
    $encoded_key = s3_encode_key($key);

    if (s3_uses_path_style()) {
        $scheme = 'https';
        if ($endpoint !== null) {
            $parts = parse_url($endpoint);
            $scheme = strtolower((string) ($parts['scheme'] ?? 'https')) ?: 'https';
            $host = $parts['host'] ?? '';
            if (isset($parts['port'])) {
                $host .= ':' . $parts['port'];
            }
            $base_path = rtrim((string) ($parts['path'] ?? ''), '/');
        } else {
            $host = 's3.' . $region . '.amazonaws.com';
            $base_path = '';
        }
        $canonical_uri = $base_path . '/' . rawurlencode($bucket) . '/' . $encoded_key;
    } else {
        $scheme = 'https';
        $host = $bucket . '.s3.' . $region . '.amazonaws.com';
        $canonical_uri = '/' . $encoded_key;
    }

    if ($host === '') {
        return [false, 0, 'Invalid AWS_S3_ENDPOINT'];
    }
    $url = $scheme . '://' . $host . $canonical_uri;

    $payload_hash = hash('sha256', $body ?? '');
    $amz_date = gmdate('Ymd\THis\Z');
    $datestamp = substr($amz_date, 0, 8);

    $sign = [
        'host'                 => $host,
        'x-amz-content-sha256' => $payload_hash,
        'x-amz-date'           => $amz_date,
    ];
    if ($credentials['token'] !== null) {
        $sign['x-amz-security-token'] = $credentials['token'];
    }
    foreach ($extra_headers as $name => $value) {
        $sign[strtolower($name)] = trim((string) $value);
    }
    ksort($sign);

    $canonical_headers = '';
    foreach ($sign as $name => $value) {
        $canonical_headers .= $name . ':' . preg_replace('/\s+/', ' ', $value) . "\n";
    }
    $signed_headers = implode(';', array_keys($sign));
    $canonical_request = implode("\n", [
        $method,
        $canonical_uri,
        '',
        $canonical_headers,
        $signed_headers,
        $payload_hash,
    ]);

    $scope = $datestamp . '/' . $region . '/s3/aws4_request';
    $string_to_sign = implode("\n", [
        'AWS4-HMAC-SHA256',
        $amz_date,
        $scope,
        hash('sha256', $canonical_request),
    ]);

    $k_date = hash_hmac('sha256', $datestamp, 'AWS4' . $credentials['secret'], true);
    $k_region = hash_hmac('sha256', $region, $k_date, true);
    $k_service = hash_hmac('sha256', 's3', $k_region, true);
    $k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
    $signature = hash_hmac('sha256', $string_to_sign, $k_signing);

    $headers = [
        'x-amz-content-sha256: ' . $payload_hash,
        'x-amz-date: ' . $amz_date,
        'Authorization: AWS4-HMAC-SHA256 Credential=' . $credentials['key'] . '/' . $scope
            . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature,
        'Expect:',
    ];
    if ($credentials['token'] !== null) {
        $headers[] = 'x-amz-security-token: ' . $credentials['token'];
    }
    foreach ($extra_headers as $name => $value) {
        $headers[] = $name . ': ' . $value;
    }

    [$status, $response, $error] = s3_http_request($method, $url, $headers, $body);
    $ok = $status >= 200 && $status < 300;
    if (!$ok) {
        $detail = $error !== '' ? $error : ('HTTP ' . $status);
        $snippet = preg_replace('/\s+/', ' ', substr(strip_tags($response), 0, 300));
        error_log('S3 ' . $method . ' ' . $key . ' failed: ' . $detail . ($snippet !== '' ? ' - ' . $snippet : ''));
    }
    return [$ok, $status, $response !== '' ? $response : $error];
}

/**
 * Upload a local file to an S3 object key.
 */
function s3_put_object(string $key, string $source_path, string $content_type): bool
{
    $body = @file_get_contents($source_path);
    if ($body === false) {
        error_log('S3 put: could not read ' . $source_path);
        return false;
    }
    [$ok] = s3_send('PUT', $key, $body, [
        'Content-Type'  => $content_type,
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
    return $ok;
}

/**
 * Delete an S3 object key. Missing objects count as success.
 */
function s3_delete_object(string $key): bool
{
    [$ok, $status] = s3_send('DELETE', $key, '', []);
    return $ok || $status === 404;
}
