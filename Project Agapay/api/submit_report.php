<?php
declare(strict_types=1);

/**
 * AGAPAY — hardware ingestion endpoint.
 *
 * POST ./api/submit_report.php  (multipart/form-data)
 * Headers: X-Device-Code: AGAPAY-01
 *          X-Device-Token: <device API token>
 *
 * Fields: category, reporting_method, gps_available, latitude, longitude,
 *         gps_accuracy_m, gps_satellites, location_label, location_address,
 *         time_source, device_created_at, battery_percent, signal_strength_dbm,
 *         cellular_network, sim_status, sim_carrier, network_type,
 *         network_status, photos[] (0..6 JPEG/PNG files)
 *
 * The report row and EVERY photo row are written inside one transaction.
 * Only when that transaction commits does the device receive
 * {"status":"confirmed_received","can_delete_temp_sd":true}.
 */

require_once __DIR__ . '/../includes/config.php';

$startedAt = microtime(true);
$requestBytes = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

function reject(string $message, int $status = 422, array $extra = []): never
{
    json_response(array_merge([
        'status'             => 'rejected',
        'message'            => $message,
        'can_delete_temp_sd' => false,
        'confirmation'       => false,
    ], $extra), $status);
}

if (!is_post()) {
    header('Allow: POST');
    reject('This endpoint accepts POST multipart/form-data only.', 405);
}

$deviceCode = trim((string) ($_SERVER['HTTP_X_DEVICE_CODE'] ?? ''));
$deviceToken = trim((string) ($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));

if ($deviceCode === '' || $deviceToken === '') {
    reject('Missing X-Device-Code or X-Device-Token header.', 401);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id, device_code, device_label, api_token_hash, is_active,
                sim_status, sim_carrier, network_type, network_status,
                signal_strength_dbm, data_usage_bytes, data_allowance_mb
         FROM authorized_devices WHERE device_code = ? LIMIT 1'
    );
    $stmt->execute([$deviceCode]);
    $device = $stmt->fetch();

    if (!$device) {
        reject('Unknown device code.', 401);
    }
    if ((int) $device['is_active'] !== 1) {
        reject('This device has been deactivated by the CDRRMO administrator.', 403);
    }
    if (!hash_equals((string) $device['api_token_hash'], hash('sha256', $deviceToken))) {
        reject('Invalid device token.', 401);
    }
} catch (Throwable $e) {
    reject('Database unavailable. Report not stored.', 503);
}

/* ------------------------------------------------------------------
 * Field validation
 * ------------------------------------------------------------------ */
$category = (string) ($_POST['category'] ?? '');
$method   = (string) ($_POST['reporting_method'] ?? '');
if (!in_array($category, AGAPAY_CATEGORIES, true)) {
    reject('category must be one of: ' . implode(', ', AGAPAY_CATEGORIES) . '.');
}
if (!in_array($method, AGAPAY_METHODS, true)) {
    reject('reporting_method must be CAMERA or ONE_TOUCH_SOS.');
}

$gpsAvailable = (string) ($_POST['gps_available'] ?? '0');
if (!in_array($gpsAvailable, ['0', '1'], true)) {
    reject('gps_available must be 0 or 1.');
}
$gpsAvailable = (int) $gpsAvailable;

$latitude = null;
$longitude = null;
$accuracy = null;
$satellites = null;
$locationLabel = trim((string) ($_POST['location_label'] ?? ''));
$locationAddress = agapay_sanitize_address($_POST['location_address'] ?? null);

if ($gpsAvailable === 1) {
    $rawLat = trim((string) ($_POST['latitude'] ?? ''));
    $rawLng = trim((string) ($_POST['longitude'] ?? ''));
    if ($rawLat === '' || $rawLng === '' || !is_numeric($rawLat) || !is_numeric($rawLng)) {
        reject('A valid satellite fix requires numeric latitude and longitude.');
    }
    $latitude = (float) $rawLat;
    $longitude = (float) $rawLng;
    if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        reject('Latitude or longitude is outside the valid range.');
    }
    if (abs($latitude) < 0.000001 && abs($longitude) < 0.000001) {
        reject('0,0 is not accepted as a valid satellite fix.');
    }
    if (isset($_POST['gps_accuracy_m']) && is_numeric($_POST['gps_accuracy_m'])) {
        $accuracy = round((float) $_POST['gps_accuracy_m'], 2);
    }
    if (isset($_POST['gps_satellites']) && is_numeric($_POST['gps_satellites'])) {
        $satellites = max(0, min(255, (int) $_POST['gps_satellites']));
    }
    // A device-supplied address wins; otherwise resolve it locally first
    // (instant, works offline) and fall back to OSM Nominatim.
    if ($locationAddress === null) {
        $locationAddress = agapay_resolve_address($latitude, $longitude);
    }
} else {
    // No fix: coordinates and any address are discarded, never stored as 0,0.
    $latitude = null;
    $longitude = null;
    $accuracy = null;
    $satellites = null;
    $locationLabel = '';
    $locationAddress = null;
}

$timeSource = (string) ($_POST['time_source'] ?? 'GNSS');
if (!in_array($timeSource, AGAPAY_TIME_SOURCES, true)) {
    reject('time_source must be GNSS or RTC.');
}

$rawDeviceTime = trim((string) ($_POST['device_created_at'] ?? ''));
if ($rawDeviceTime === '') {
    $deviceTime = new DateTimeImmutable('now', new DateTimeZone(AGAPAY_DISPLAY_TZ));
} else {
    try {
        $deviceTime = new DateTimeImmutable($rawDeviceTime);
        $deviceTime = $deviceTime->setTimezone(new DateTimeZone(AGAPAY_DISPLAY_TZ));
    } catch (Throwable $e) {
        reject('device_created_at is not a valid ISO-8601 timestamp.');
    }
}
$serverNow = new DateTimeImmutable('now', new DateTimeZone(AGAPAY_DISPLAY_TZ));
if ($deviceTime->getTimestamp() > $serverNow->getTimestamp() + 600) {
    reject('Device timestamp is more than 10 minutes ahead of server time.');
}

$battery = null;
if (isset($_POST['battery_percent']) && is_numeric($_POST['battery_percent'])) {
    $battery = max(0, min(100, (int) $_POST['battery_percent']));
}
$signal = null;
if (isset($_POST['signal_strength_dbm']) && is_numeric($_POST['signal_strength_dbm'])) {
    $signal = max(-140, min(0, (int) $_POST['signal_strength_dbm']));
}
$cellular = substr(trim((string) ($_POST['cellular_network'] ?? '')), 0, 40);
if ($cellular === '') {
    $cellular = '4G LTE';
}

/* ------------------------------------------------------------------
 * SIM / cellular gating (SIMCom A7670SA)
 * ------------------------------------------------------------------ */
$simStatus = strtoupper(trim((string) ($_POST['sim_status'] ?? (string) $device['sim_status'])));
if (!in_array($simStatus, ['ACTIVE', 'NO_SIM', 'SIM_ERROR'], true)) {
    $simStatus = 'ACTIVE';
}
$networkStatus = strtoupper(trim((string) ($_POST['network_status'] ?? (string) $device['network_status'])));
if (!in_array($networkStatus, ['CONNECTED', 'WEAK', 'OFFLINE'], true)) {
    $networkStatus = 'CONNECTED';
}
$simCarrier = substr(trim((string) ($_POST['sim_carrier'] ?? (string) $device['sim_carrier'])), 0, 50);
if ($simCarrier === '') {
    $simCarrier = 'Smart LTE';
}
$networkType = substr(trim((string) ($_POST['network_type'] ?? (string) $device['network_type'])), 0, 30);
if ($networkType === '') {
    $networkType = '4G LTE';
}

if ($simStatus !== 'ACTIVE' || $networkStatus === 'OFFLINE') {
    reject(
        'Transmission Failed: No active SIM / cellular data unavailable. No SMS fallback or offline queueing.',
        503,
        [
            'error'              => 'no_cellular_data',
            'sim_status'         => $simStatus,
            'network_status'     => $networkStatus,
            'sms_fallback'       => false,
            'offline_queue'      => false,
            'can_delete_temp_sd' => false,
        ]
    );
}

/* ------------------------------------------------------------------
 * Photo normalisation
 * ------------------------------------------------------------------ */
$files = [];
if (isset($_FILES['photos']) && is_array($_FILES['photos']['name'])) {
    foreach ($_FILES['photos']['name'] as $i => $name) {
        $error = (int) ($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if (count($files) >= AGAPAY_MAX_PHOTOS) {
            reject('A maximum of ' . AGAPAY_MAX_PHOTOS . ' photos can be attached to one report.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            reject('A photo upload failed (PHP error code ' . $error . '). Nothing was stored.');
        }
        $size = (int) ($_FILES['photos']['size'][$i] ?? 0);
        if ($size <= 0 || $size > AGAPAY_MAX_PHOTO_BYTES) {
            reject('Each photo must be between 1 byte and ' . (AGAPAY_MAX_PHOTO_BYTES / 1048576) . ' MB.');
        }
        $tmpPath = (string) ($_FILES['photos']['tmp_name'][$i] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            reject('A photo upload could not be verified as a genuine upload.');
        }
        $info = @getimagesize($tmpPath);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            reject('Only JPEG and PNG photos are accepted.');
        }
        $files[] = ['tmp' => $tmpPath, 'mime' => $mime, 'size' => $size];
    }
}

if ($method === 'ONE_TOUCH_SOS') {
    // Photos already captured before the SOS press stay attached (allowed), none required.
}

/* ------------------------------------------------------------------
 * Atomic write
 * ------------------------------------------------------------------ */
$uploadDir = agapay_upload_dir();
$moved = [];
$pdo = db();

try {
    $pdo->beginTransaction();

    $tempCode = 'PENDING-' . bin2hex(random_bytes(6));
    $insert = $pdo->prepare(
        'INSERT INTO incident_reports
         (report_code, device_id, device_code, category, reporting_method, gps_available, latitude, longitude,
          gps_accuracy_m, gps_satellites, location_label, location_address, time_source, device_created_at,
          server_received_at, payload_bytes, processing_ms, battery_percent, signal_strength_dbm,
          cellular_network, sim_carrier, network_type, photo_count, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([
        $tempCode,
        (int) $device['id'],
        $device['device_code'],
        $category,
        $method,
        $gpsAvailable,
        $latitude !== null ? number_format($latitude, 7, '.', '') : null,
        $longitude !== null ? number_format($longitude, 7, '.', '') : null,
        $accuracy,
        $satellites,
        $locationLabel !== '' ? substr($locationLabel, 0, 160) : null,
        $locationAddress,
        $timeSource,
        $deviceTime->format('Y-m-d H:i:s'),
        $serverNow->format('Y-m-d H:i:s'),
        $requestBytes,
        0, // updated after commit-time measurement
        $battery,
        $signal,
        $cellular,
        $simCarrier,
        $networkType,
        count($files),
        'CONFIRMED_RECEIVED',
        $serverNow->format('Y-m-d H:i:s'),
    ]);

    $reportId = (int) $pdo->lastInsertId();
    $reportCode = 'AGP-' . date('ymd') . '-' . str_pad((string) $reportId, 5, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE incident_reports SET report_code = ? WHERE id = ?')->execute([$reportCode, $reportId]);

    $photoInsert = $pdo->prepare(
        'INSERT INTO incident_photos (report_id, file_name, mime_type, byte_size, sha256, sort_order, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($files as $index => $file) {
        $extension = $file['mime'] === 'image/png' ? 'png' : 'jpg';
        $fileName = sprintf('rpt-%d-%s-%02d.%s', $reportId, date('Ymd-His'), $index + 1, $extension);
        $destination = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($file['tmp'], $destination)) {
            throw new RuntimeException('Unable to store photo ' . ($index + 1) . ' on the server.');
        }
        $moved[] = $destination;

        $photoInsert->execute([
            $reportId,
            $fileName,
            $file['mime'],
            (int) filesize($destination),
            hash_file('sha256', $destination),
            $index,
            $serverNow->format('Y-m-d H:i:s'),
        ]);
    }

    // Actual transmitted payload = multipart form metadata + every photo byte.
    $storedBytes = (int) $pdo->query('SELECT COALESCE(SUM(byte_size), 0) FROM incident_photos WHERE report_id = ' . $reportId)->fetchColumn();
    $metadataBytes = strlen(http_build_query($_POST));
    $payloadBytes = $requestBytes > 0 ? $requestBytes : ($storedBytes + $metadataBytes);
    $processingMs = (int) round((microtime(true) - $startedAt) * 1000);
    $pdo->prepare('UPDATE incident_reports SET payload_bytes = ?, processing_ms = ? WHERE id = ?')
        ->execute([$payloadBytes, $processingMs, $reportId]);

    // Cellular telemetry snapshot + real mobile data usage accounting.
    $pdo->prepare(
        'UPDATE authorized_devices
         SET last_seen_at = ?, last_report_at = ?, sim_status = ?, sim_carrier = ?,
             network_type = ?, network_status = ?, signal_strength_dbm = ?,
             data_usage_bytes = data_usage_bytes + ?
         WHERE id = ?'
    )->execute([
        $serverNow->format('Y-m-d H:i:s'),
        $serverNow->format('Y-m-d H:i:s'),
        $simStatus,
        $simCarrier,
        $networkType,
        $networkStatus,
        $signal ?? (int) $device['signal_strength_dbm'],
        $payloadBytes,
        (int) $device['id'],
    ]);

    $usageStmt = $pdo->prepare('SELECT data_usage_bytes, data_allowance_mb FROM authorized_devices WHERE id = ? LIMIT 1');
    $usageStmt->execute([(int) $device['id']]);
    $usageRow = $usageStmt->fetch() ?: ['data_usage_bytes' => 0, 'data_allowance_mb' => 500];

    $pdo->commit();

    json_response([
        'status'             => 'confirmed_received',
        'ok'                 => true,
        'confirmation'       => true,
        'report_id'          => $reportCode,
        'report_db_id'       => $reportId,
        'photos_saved'       => count($files),
        'photos_received'    => count($files),
        'server_received_at' => $serverNow->format('Y-m-d H:i:s'),
        'device_created_at'  => $deviceTime->format('Y-m-d H:i:s'),
        'time_source'        => $timeSource,
        'gps_available'      => $gpsAvailable === 1,
        'location_address'   => $locationAddress,
        'processing_ms'      => $processingMs,
        'payload_bytes'      => $payloadBytes,
        'device_code'        => $device['device_code'],
        'sim_status'         => $simStatus,
        'sim_carrier'        => $simCarrier,
        'network_type'       => $networkType,
        'network_status'     => $networkStatus,
        'signal_strength_dbm'=> $signal ?? (int) $device['signal_strength_dbm'],
        'data_usage_bytes'   => (int) $usageRow['data_usage_bytes'],
        'data_allowance_mb'  => (int) $usageRow['data_allowance_mb'],
        'can_delete_temp_sd' => true,
        'message'            => 'Report and all photos committed atomically. Temporary MicroSD photos may now be deleted.',
    ], 201);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($moved as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
    reject('The report could not be committed. Nothing was stored and temporary MicroSD photos must be kept.', 500, [
        'error' => 'transaction_failed',
    ]);
}
