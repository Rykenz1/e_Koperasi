<?php
// api/upload_product_image.php - One-image-per-request uploader for the
// admin "Bulk images" tool. Keeps each request small (PHP upload limits) and
// lets the client report progress and retry individual failures.
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/upload_image.php';
require_once __DIR__ . '/../includes/csrf_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function upload_image_json(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    upload_image_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    upload_image_json(401, ['ok' => false, 'error' => 'Unauthorized']);
}
if ($_SESSION['role'] !== 'Admin') {
    upload_image_json(403, ['ok' => false, 'error' => 'Admin access is required.']);
}
if (!csrf_valid($_POST['csrf_token'] ?? '')) {
    upload_image_json(403, ['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.']);
}

$target_type = (string) ($_POST['target_type'] ?? '');
$target_id   = intval($_POST['target_id'] ?? 0);
$overwrite   = ($_POST['overwrite'] ?? '') === '1';

if (!in_array($target_type, ['product', 'group'], true) || $target_id <= 0) {
    upload_image_json(422, ['ok' => false, 'error' => 'Invalid image target.']);
}

try {
    $result = assign_image_to_target($conn, $target_type, $target_id, $_FILES['image'] ?? [], $overwrite);
} catch (Throwable $e) {
    error_log('Bulk product image upload failed: ' . $e->getMessage());
    upload_image_json(500, ['ok' => false, 'error' => 'Server error while saving the image.']);
}

if (!$result['ok']) {
    upload_image_json(422, ['ok' => false, 'error' => $result['error'] ?? 'The image could not be saved.']);
}

upload_image_json(200, [
    'ok'            => true,
    'target_type'   => $target_type,
    'target_id'     => $target_id,
    'image_url'     => product_image_url($result['image_url']),
    'image_url_raw' => $result['image_url'],
]);
