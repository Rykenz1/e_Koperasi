<?php
// includes/upload_image.php
// Shared product-image upload handling. Keeping it in one place means the
// storage backend only has to change here: when AWS_S3_BUCKET is configured
// (see includes/s3_client.php) validated images are stored in S3, otherwise
// they stay on local disk under uploads/products/.

require_once __DIR__ . '/s3_client.php';

const PRODUCT_IMAGE_DIR          = __DIR__ . '/../uploads/products';
const PRODUCT_IMAGE_URL_PREFIX   = 'uploads/products/';
const PRODUCT_IMAGE_DEFAULT      = 'uploads/products/default.png';
const PRODUCT_IMAGE_MAX_BYTES    = 5 * 1024 * 1024;

// Uploads are converted to a single WebP asset before storage. cwebp is the
// preferred encoder (XAMPP ships one locally; Amazon Linux can install
// libwebp-tools). If no encoder is available the validated original is stored.
const PRODUCT_IMAGE_WEBP_QUALITY  = 82;
const PRODUCT_IMAGE_WEBP_MAX_EDGE = 1600;
const PRODUCT_IMAGE_CWEBP_PATHS   = [
    '/opt/lampp/bin/cwebp',
    '/usr/bin/cwebp',
    '/usr/local/bin/cwebp',
];

const PRODUCT_IMAGE_ALLOWED_MIME = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

/**
 * Locate the cwebp binary. CWEBP_PATH overrides the default search list.
 */
function product_image_cwebp_path(): ?string
{
    $candidates = [];
    $configured = getenv('CWEBP_PATH');
    if (is_string($configured) && trim($configured) !== '') {
        $candidates[] = trim($configured);
    }
    $candidates = array_merge($candidates, PRODUCT_IMAGE_CWEBP_PATHS);

    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Convert a validated JPEG/PNG/WebP file into a temporary WebP file.
 *
 * The caller owns and must unlink() the returned temp path. Returns null when
 * no encoder is available or conversion fails, so callers can fall back to
 * storing the validated original.
 */
function convert_product_image_to_webp(string $source_path): ?string
{
    if (!function_exists('proc_open')) {
        return null;
    }
    $cwebp = product_image_cwebp_path();
    if ($cwebp === null) {
        return null;
    }

    $info = @getimagesize($source_path);
    if ($info === false) {
        return null;
    }
    $width  = (int) $info[0];
    $height = (int) $info[1];

    $destination = tempnam(sys_get_temp_dir(), 'prod_webp_');
    if ($destination === false) {
        return null;
    }

    // Keep EXIF/ICC so EXIF orientation still renders correctly; cwebp will
    // copy them only when present. Quality and max edge keep assets modest.
    $command = [
        $cwebp,
        '-quiet',
        '-q', (string) PRODUCT_IMAGE_WEBP_QUALITY,
        '-metadata', 'exif,icc',
    ];

    if ($width > PRODUCT_IMAGE_WEBP_MAX_EDGE || $height > PRODUCT_IMAGE_WEBP_MAX_EDGE) {
        $command[] = '-resize';
        if ($width >= $height) {
            $command[] = (string) PRODUCT_IMAGE_WEBP_MAX_EDGE;
            $command[] = '0';
        } else {
            $command[] = '0';
            $command[] = (string) PRODUCT_IMAGE_WEBP_MAX_EDGE;
        }
    }

    $command[] = $source_path;
    $command[] = '-o';
    $command[] = $destination;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        @unlink($destination);
        return null;
    }

    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($process);

    $size = @filesize($destination);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($destination);
    if ($exit_code !== 0 || $size === false || $size === 0
        || $mime !== 'image/webp' || @getimagesize($destination) === false) {
        @unlink($destination);
        return null;
    }

    return $destination;
}

/**
 * Resolve a stored product image value (S3/CDN URL or legacy relative path)
 * to the URL the browser should load. The tracked placeholder stays local so
 * the fallback image works even before anything is synced to S3.
 */
function product_image_url(?string $path): string
{
    $path = trim((string) $path);
    if ($path === '' || $path === PRODUCT_IMAGE_DEFAULT) {
        return PRODUCT_IMAGE_DEFAULT;
    }
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    if (s3_is_configured()) {
        return s3_public_url($path);
    }
    return $path;
}

/**
 * Validate and store an uploaded product image.
 *
 * @param array $file One entry from $_FILES, e.g. $_FILES['product_image'].
 * @return array{ok: bool, path: ?string, error: ?string}
 *         `path` is null when the user simply did not choose a file.
 */
function save_product_image(array $file): array
{
    $error_code = $file['error'] ?? UPLOAD_ERR_NO_FILE;

    // Optional field: no file selected is not an error.
    if ($error_code === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'error' => null];
    }

    $upload_errors = [
        UPLOAD_ERR_INI_SIZE   => 'The image is larger than the server allows.',
        UPLOAD_ERR_FORM_SIZE  => 'The image is too large.',
        UPLOAD_ERR_PARTIAL    => 'The image was only partially uploaded. Please try again.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server error: the upload temp directory is missing.',
        UPLOAD_ERR_CANT_WRITE => 'Server error: the uploaded file could not be written.',
        UPLOAD_ERR_EXTENSION  => 'The upload was blocked by a server extension.',
    ];

    if ($error_code !== UPLOAD_ERR_OK) {
        return [
            'ok'    => false,
            'path'  => null,
            'error' => $upload_errors[$error_code] ?? 'The image could not be uploaded.',
        ];
    }

    $tmp_path = $file['tmp_name'] ?? '';
    if ($tmp_path === '' || !is_uploaded_file($tmp_path)) {
        return ['ok' => false, 'path' => null, 'error' => 'Invalid upload.'];
    }

    $size = filesize($tmp_path);
    if ($size === false || $size > PRODUCT_IMAGE_MAX_BYTES) {
        return ['ok' => false, 'path' => null, 'error' => 'Image must be 5 MB or smaller.'];
    }

    // Verify the real content type - never trust the client-supplied type.
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp_path);
    if (!isset(PRODUCT_IMAGE_ALLOWED_MIME[$mime])) {
        return ['ok' => false, 'path' => null, 'error' => 'Only JPG, PNG or WEBP images are allowed.'];
    }

    // Second gate: make sure the bytes actually decode as an image.
    $info = @getimagesize($tmp_path);
    if ($info === false) {
        return ['ok' => false, 'path' => null, 'error' => 'The file is not a valid image.'];
    }

    $use_s3 = s3_is_configured();
    if (!$use_s3
        && !is_dir(PRODUCT_IMAGE_DIR)
        && !mkdir(PRODUCT_IMAGE_DIR, 0775, true)
        && !is_dir(PRODUCT_IMAGE_DIR)) {
        return ['ok' => false, 'path' => null, 'error' => 'Server error: the upload folder is not writable.'];
    }

    // Store a single canonical WebP asset when the encoder is available;
    // otherwise keep the validated original so uploads still work. Existing
    // WebP uploads within the size limit are kept byte-for-byte.
    $already_webp = $mime === 'image/webp'
        && $info[0] <= PRODUCT_IMAGE_WEBP_MAX_EDGE
        && $info[1] <= PRODUCT_IMAGE_WEBP_MAX_EDGE;
    $webp_tmp = $already_webp ? null : convert_product_image_to_webp($tmp_path);
    $extension = $webp_tmp !== null ? 'webp' : PRODUCT_IMAGE_ALLOWED_MIME[$mime];

    // Server-generated name: no user input, no path traversal, no overwrite.
    $filename    = uniqid('prod_', true) . '.' . $extension;
    $destination = PRODUCT_IMAGE_DIR . '/' . $filename;

    if ($use_s3) {
        $key = PRODUCT_IMAGE_URL_PREFIX . $filename;
        $source = $webp_tmp !== null ? $webp_tmp : $tmp_path;
        $content_type = $webp_tmp !== null ? 'image/webp' : $mime;
        $uploaded = s3_put_object($key, $source, $content_type);
        if ($webp_tmp !== null) {
            @unlink($webp_tmp);
        }
        if (!$uploaded) {
            return ['ok' => false, 'path' => null, 'error' => 'Server error: the image could not be saved.'];
        }
        return [
            'ok'    => true,
            'path'  => s3_public_url($key),
            'error' => null,
        ];
    }

    if ($webp_tmp !== null) {
        $saved = @rename($webp_tmp, $destination);
        if (!$saved) {
            $saved = @copy($webp_tmp, $destination);
        }
        @unlink($webp_tmp);
    } else {
        $saved = move_uploaded_file($tmp_path, $destination);
    }

    if (!$saved) {
        return ['ok' => false, 'path' => null, 'error' => 'Server error: the image could not be saved.'];
    }
    @chmod($destination, 0644);

    return [
        'ok'    => true,
        'path'  => PRODUCT_IMAGE_URL_PREFIX . $filename,
        'error' => null,
    ];
}

/**
 * Validate, store and attach an uploaded image to one product or product
 * group. Used by the admin bulk image uploader; the server is always the
 * authority on whether a target exists and whether it may be replaced.
 *
 * @param string $target_type 'product' or 'group'
 * @param array  $file        One entry from $_FILES
 * @return array{ok: bool, path: ?string, image_url: ?string, error: ?string}
 */
function assign_image_to_target(mysqli $conn, string $target_type, int $target_id, array $file, bool $overwrite): array
{
    $fields = [
        'product' => ['table' => 'product', 'id_col' => 'product_id', 'label' => 'Product'],
        'group'   => ['table' => 'product_group', 'id_col' => 'group_id', 'label' => 'Product group'],
    ];
    if (!isset($fields[$target_type]) || $target_id <= 0) {
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => 'Invalid image target.'];
    }
    $table = $fields[$target_type]['table'];
    $id_col = $fields[$target_type]['id_col'];
    $label = $fields[$target_type]['label'];

    $get = $conn->prepare("SELECT image_url FROM $table WHERE $id_col = ?");
    $get->bind_param('i', $target_id);
    $get->execute();
    $row = $get->get_result()->fetch_assoc();
    $get->close();

    if (!$row) {
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => "$label not found."];
    }

    $current = $row['image_url'] ?? null;
    $has_current = is_string($current)
        && trim($current) !== ''
        && $current !== PRODUCT_IMAGE_DEFAULT;

    if ($has_current && !$overwrite) {
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => "$label already has an image."];
    }

    $upload = save_product_image($file);
    if (!$upload['ok']) {
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => $upload['error']];
    }
    if ($upload['path'] === null) {
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => 'Choose an image to upload.'];
    }

    $new_path = $upload['path'];
    $upd = $conn->prepare("UPDATE $table SET image_url = ? WHERE $id_col = ?");
    $upd->bind_param('si', $new_path, $target_id);
    $executed = $upd->execute();
    $upd->close();

    if (!$executed) {
        delete_product_image($new_path);
        return ['ok' => false, 'path' => null, 'image_url' => null, 'error' => 'The image could not be attached to the product.'];
    }

    // Drop the old file only after the new path is safely saved, and only
    // when no other product or group still points at that same asset.
    if ($has_current && $current !== $new_path) {
        $refs = 0;
        foreach ([['product', 'product_id'], ['product_group', 'group_id']] as [$ref_table, $ref_id_col]) {
            $chk = $conn->prepare("SELECT COUNT(*) AS uses FROM $ref_table WHERE image_url = ?");
            $chk->bind_param('s', $current);
            $chk->execute();
            $counts = $chk->get_result()->fetch_assoc();
            $chk->close();
            $refs += intval($counts['uses'] ?? 0);
        }
        if ($refs === 0) {
            delete_product_image($current);
        }
    }

    return ['ok' => true, 'path' => $new_path, 'image_url' => $new_path, 'error' => null];
}

/**
 * Remove a stored product image. Silently ignores null, the placeholder,
 * and anything that does not map to an uploads/products/ file. Accepts both
 * new absolute S3/CDN URLs and legacy relative paths.
 */
function delete_product_image(?string $path): void
{
    if ($path === null) {
        return;
    }
    $path = trim($path);
    if ($path === '' || $path === PRODUCT_IMAGE_DEFAULT) {
        return;
    }

    // Map an asset URL or relative key back to its uploads/products/<file> key.
    $key = $path;
    if (s3_is_configured()) {
        $base = rtrim(s3_public_base_url(), '/') . '/';
        if (str_starts_with($path, $base)) {
            $key = substr($path, strlen($base));
        }
    }
    if (preg_match('#^https?://[^/]+/(.+)$#i', $key, $m)) {
        $key = $m[1];
    }
    if (!preg_match('#^uploads/products/[A-Za-z0-9._-]+$#', $key) || str_contains($key, '..')) {
        return;
    }

    $filename = basename($key);
    if ($filename === '' || $filename === 'default.png') {
        return;
    }

    if (s3_is_configured()) {
        s3_delete_object($key);
        return;
    }

    $root     = realpath(PRODUCT_IMAGE_DIR);
    $absolute = realpath(PRODUCT_IMAGE_DIR . '/' . $filename);
    if ($root === false || $absolute === false || dirname($absolute) !== $root) {
        return;
    }

    @unlink($absolute);
}
