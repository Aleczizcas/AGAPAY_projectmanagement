<?php
declare(strict_types=1);

/**
 * AGAPAY — authenticated incident photo streaming.
 * GET ./view_photo.php?id=123[&download=1]
 *
 * Photos live outside the document-readable area (uploads/incidents/.htaccess
 * denies direct access) and are only served to signed-in CDRRMO personnel.
 */

require_once __DIR__ . '/includes/config.php';

$user = require_login();

$photoId = (int) ($_GET['id'] ?? 0);
if ($photoId <= 0) {
    http_response_code(400);
    exit('A valid photo id is required.');
}

try {
    $stmt = db()->prepare(
        'SELECT p.file_name, p.mime_type, p.byte_size, r.report_code
         FROM incident_photos p
         JOIN incident_reports r ON r.id = p.report_id
         WHERE p.id = ? LIMIT 1'
    );
    $stmt->execute([$photoId]);
    $photo = $stmt->fetch();
} catch (Throwable $e) {
    http_response_code(503);
    exit('Photo storage is unavailable.');
}

if (!$photo) {
    http_response_code(404);
    exit('Photo not found.');
}

$baseDir = realpath(agapay_upload_dir());
$path = realpath(agapay_upload_dir() . DIRECTORY_SEPARATOR . basename((string) $photo['file_name']));

if ($baseDir === false || $path === false || !str_starts_with($path, $baseDir) || !is_file($path)) {
    http_response_code(404);
    exit('Photo file is no longer available.');
}

$mime = in_array($photo['mime_type'], ['image/jpeg', 'image/png'], true) ? $photo['mime_type'] : 'application/octet-stream';
$download = isset($_GET['download']);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . basename($path) . '"');
readfile($path);
exit;
