<?php
declare(strict_types=1);

/**
 * AGAPAY — incident report CSV export (session authenticated).
 * GET ./api/export_csv.php with the same optional filters as get_reports.php
 */

require_once __DIR__ . '/../includes/config.php';

$user = require_login_api();

$where = [];
$params = [];

$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = '(r.report_code LIKE :q OR r.device_code LIKE :q OR r.location_label LIKE :q OR r.location_address LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}
$category = (string) ($_GET['category'] ?? '');
if (in_array($category, AGAPAY_CATEGORIES, true)) {
    $where[] = 'r.category = :category';
    $params[':category'] = $category;
}
$method = (string) ($_GET['method'] ?? '');
if (in_array($method, AGAPAY_METHODS, true)) {
    $where[] = 'r.reporting_method = :method';
    $params[':method'] = $method;
}
$gps = (string) ($_GET['gps'] ?? '');
if ($gps === 'valid') {
    $where[] = 'r.gps_available = 1';
} elseif ($gps === 'unavailable') {
    $where[] = 'r.gps_available = 0';
}
$timeSource = (string) ($_GET['time_source'] ?? '');
if (in_array($timeSource, AGAPAY_TIME_SOURCES, true)) {
    $where[] = 'r.time_source = :time_source';
    $params[':time_source'] = $timeSource;
}
$dateFrom = (string) ($_GET['date_from'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = 'r.server_received_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}
$dateTo = (string) ($_GET['date_to'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = 'r.server_received_at <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

$sql = "SELECT r.report_code, r.device_code, r.category, r.reporting_method,
               CASE WHEN r.gps_available = 1 THEN 'Valid Fix' ELSE 'Location Unavailable' END AS gps_status,
               r.latitude, r.longitude, r.location_address, r.gps_accuracy_m, r.gps_satellites, r.location_label,
               r.time_source, r.device_created_at, r.server_received_at, r.photo_count, r.status,
               COALESCE(u.full_name, '') AS reviewer, r.reviewed_at, r.review_note,
               r.processing_ms, r.payload_bytes, r.battery_percent, r.signal_strength_dbm, r.cellular_network,
               r.sim_carrier, r.network_type
        FROM incident_reports r
        LEFT JOIN authorized_users u ON u.id = r.reviewed_by";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY r.server_received_at DESC, r.id DESC';

try {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    audit_log('export_csv', count($rows) . ' report row(s) exported', $user['username'], (int) $user['id']);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Export failed: the database is unavailable.');
}

$filename = 'agapay_incident_reports_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

fputcsv($out, [
    'Report ID', 'Device Code', 'Assistance Category', 'Reporting Method', 'GPS Status',
    'Specific Location', 'Latitude', 'Longitude', 'GPS Accuracy (m)', 'Satellites', 'Device Location Label',
    'Time Source', 'Device Created Time (PHT)', 'Server Received Time (PHT)',
    'Photos', 'Review Status', 'Reviewed By', 'Reviewed At', 'Human Monitoring Note',
    'Processing (ms)', 'Payload (bytes)', 'Battery (%)', 'Signal (dBm)', 'Cellular Network',
    'SIM Carrier', 'Network Type',
]);

foreach ($rows as $row) {
    fputcsv($out, [
        $row['report_code'],
        $row['device_code'],
        $row['category'],
        $row['reporting_method'],
        $row['gps_status'],
        $row['location_address'] ?? '',
        $row['latitude'] !== null ? $row['latitude'] : '',
        $row['longitude'] !== null ? $row['longitude'] : '',
        $row['gps_accuracy_m'] !== null ? $row['gps_accuracy_m'] : '',
        $row['gps_satellites'] !== null ? $row['gps_satellites'] : '',
        $row['location_label'] ?? '',
        $row['time_source'],
        $row['device_created_at'],
        $row['server_received_at'],
        $row['photo_count'],
        $row['status'] === 'REVIEWED' ? 'Reviewed (manual)' : 'Confirmed Received',
        $row['reviewer'],
        $row['reviewed_at'] ?? '',
        $row['review_note'] ?? '',
        $row['processing_ms'],
        $row['payload_bytes'],
        $row['battery_percent'] ?? '',
        $row['signal_strength_dbm'] ?? '',
        $row['cellular_network'] ?? '',
        $row['sim_carrier'] ?? '',
        $row['network_type'] ?? '',
    ]);
}
fclose($out);
exit;
