<?php
declare(strict_types=1);

/**
 * AGAPAY — dashboard polling endpoint.
 * GET ./api/get_reports.php?category=...&method=...&gps=...&time_source=...&q=...&date_from=...&date_to=...
 *
 * Session authenticated. Returns KPI statistics plus the filtered report feed
 * (with attached photo metadata) for the Command Center dashboard.
 */

require_once __DIR__ . '/../includes/config.php';

$user = require_login_api();

try {
    $pdo = db();

    /* ------------------------------------------------------------
     * Global KPI statistics (unfiltered)
     * ---------------------------------------------------------- */
    $stats = [
        'total_all'      => (int) $pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn(),
        'total_today'    => (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE DATE(server_received_at) = CURDATE()')->fetchColumn(),
        'reviewed_all'   => (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE status = 'REVIEWED'")->fetchColumn(),
        'photos_all'     => (int) $pdo->query('SELECT COALESCE(SUM(photo_count), 0) FROM incident_reports')->fetchColumn(),
        'categories'     => [],
        'methods'        => [],
        'gps'            => ['valid' => 0, 'unavailable' => 0],
        'time_sources'   => ['GNSS' => 0, 'RTC' => 0],
    ];

    $catRows = $pdo->query(
        "SELECT category, COUNT(*) AS total,
                SUM(DATE(server_received_at) = CURDATE()) AS today
         FROM incident_reports GROUP BY category"
    )->fetchAll();
    foreach (AGAPAY_CATEGORIES as $category) {
        $stats['categories'][$category] = ['all' => 0, 'today' => 0];
    }
    foreach ($catRows as $row) {
        $stats['categories'][$row['category']] = ['all' => (int) $row['total'], 'today' => (int) $row['today']];
    }

    foreach (AGAPAY_METHODS as $method) {
        $stats['methods'][$method] = ['all' => 0, 'today' => 0];
    }
    $methodRows = $pdo->query(
        "SELECT reporting_method, COUNT(*) AS total,
                SUM(DATE(server_received_at) = CURDATE()) AS today
         FROM incident_reports GROUP BY reporting_method"
    )->fetchAll();
    foreach ($methodRows as $row) {
        $stats['methods'][$row['reporting_method']] = ['all' => (int) $row['total'], 'today' => (int) $row['today']];
    }

    $gpsRow = $pdo->query(
        'SELECT SUM(gps_available = 1) AS valid_count, SUM(gps_available = 0) AS unavailable_count FROM incident_reports'
    )->fetch();
    $stats['gps']['valid'] = (int) ($gpsRow['valid_count'] ?? 0);
    $stats['gps']['unavailable'] = (int) ($gpsRow['unavailable_count'] ?? 0);

    $tsRows = $pdo->query('SELECT time_source, COUNT(*) AS total FROM incident_reports GROUP BY time_source')->fetchAll();
    foreach ($tsRows as $row) {
        $stats['time_sources'][$row['time_source']] = (int) $row['total'];
    }

    $stats['avg_processing_ms'] = (int) round((float) $pdo->query('SELECT COALESCE(AVG(processing_ms), 0) FROM incident_reports')->fetchColumn());
    $stats['devices_online'] = (int) $pdo->query('SELECT COUNT(*) FROM authorized_devices WHERE is_active = 1')->fetchColumn();

    /* ------------------------------------------------------------
     * Filtered feed
     * ---------------------------------------------------------- */
    $where = [];
    $params = [];

    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(r.report_code LIKE :q OR r.device_code LIKE :q OR r.location_label LIKE :q OR r.location_address LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }

    $category = (string) ($_GET['category'] ?? '');
    if ($category !== '' && in_array($category, AGAPAY_CATEGORIES, true)) {
        $where[] = 'r.category = :category';
        $params[':category'] = $category;
    }

    $method = (string) ($_GET['method'] ?? '');
    if ($method !== '' && in_array($method, AGAPAY_METHODS, true)) {
        $where[] = 'r.reporting_method = :method';
        $params[':method'] = $method;
    }

    $gpsFilter = (string) ($_GET['gps'] ?? '');
    if ($gpsFilter === 'valid') {
        $where[] = 'r.gps_available = 1';
    } elseif ($gpsFilter === 'unavailable') {
        $where[] = 'r.gps_available = 0';
    }

    $timeSource = (string) ($_GET['time_source'] ?? '');
    if ($timeSource !== '' && in_array($timeSource, AGAPAY_TIME_SOURCES, true)) {
        $where[] = 'r.time_source = :time_source';
        $params[':time_source'] = $timeSource;
    }

    $status = (string) ($_GET['status'] ?? '');
    if (in_array($status, ['CONFIRMED_RECEIVED', 'REVIEWED'], true)) {
        $where[] = 'r.status = :status';
        $params[':status'] = $status;
    }

    $dateFrom = (string) ($_GET['date_from'] ?? '');
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = 'r.server_received_at >= :date_from';
        $params[':date_from'] = $dateFrom . ' 00:00:00';
    }
    $dateTo = (string) ($_GET['date_to'] ?? '');
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = 'r.server_received_at <= :date_to';
        $params[':date_to'] = $dateTo . ' 23:59:59';
    }

    $limit = (int) ($_GET['limit'] ?? 120);
    $limit = max(1, min(300, $limit));

    $sql = "SELECT r.id, r.report_code, r.device_code, r.category, r.reporting_method, r.gps_available,
                   r.latitude, r.longitude, r.gps_accuracy_m, r.gps_satellites, r.location_label,
                   r.location_address,
                   r.time_source, r.device_created_at, r.server_received_at, r.photo_count, r.status,
                   r.review_note, r.reviewed_at, r.processing_ms, r.payload_bytes, r.battery_percent,
                   r.signal_strength_dbm, r.cellular_network, r.sim_carrier, r.network_type,
                   u.full_name AS reviewer_name
            FROM incident_reports r
            LEFT JOIN authorized_users u ON u.id = r.reviewed_by";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.server_received_at DESC, r.id DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $reports = $stmt->fetchAll();

    /* Attach photo metadata for the returned reports */
    $photosByReport = [];
    if ($reports) {
        $ids = array_map(static fn(array $r): int => (int) $r['id'], $reports);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $photoStmt = $pdo->prepare(
            "SELECT id, report_id, file_name, mime_type, byte_size, sort_order
             FROM incident_photos WHERE report_id IN ($in) ORDER BY sort_order, id"
        );
        $photoStmt->execute($ids);
        foreach ($photoStmt->fetchAll() as $photo) {
            $photosByReport[(int) $photo['report_id']][] = [
                'id'        => (int) $photo['id'],
                'file_name' => $photo['file_name'],
                'mime_type' => $photo['mime_type'],
                'byte_size' => (int) $photo['byte_size'],
                'url'       => './view_photo.php?id=' . (int) $photo['id'],
            ];
        }
    }

    $out = [];
    foreach ($reports as $report) {
        $out[] = [
            'id'                => (int) $report['id'],
            'report_code'       => $report['report_code'],
            'device_code'       => $report['device_code'],
            'category'          => $report['category'],
            'reporting_method'  => $report['reporting_method'],
            'gps_available'     => (int) $report['gps_available'],
            'latitude'          => $report['latitude'],
            'longitude'         => $report['longitude'],
            'gps_accuracy_m'    => $report['gps_accuracy_m'],
            'gps_satellites'    => $report['gps_satellites'],
            'location_label'    => $report['location_label'],
            'location_address'  => $report['location_address'],
            'time_source'       => $report['time_source'],
            'device_created_at' => $report['device_created_at'],
            'server_received_at'=> $report['server_received_at'],
            'photo_count'       => (int) $report['photo_count'],
            'status'            => $report['status'],
            'review_note'       => $report['review_note'],
            'reviewed_at'       => $report['reviewed_at'],
            'reviewer_name'     => $report['reviewer_name'],
            'processing_ms'     => (int) $report['processing_ms'],
            'payload_bytes'     => (int) $report['payload_bytes'],
            'battery_percent'   => $report['battery_percent'] !== null ? (int) $report['battery_percent'] : null,
            'signal_strength_dbm' => $report['signal_strength_dbm'] !== null ? (int) $report['signal_strength_dbm'] : null,
            'cellular_network'  => $report['cellular_network'],
            'sim_carrier'       => $report['sim_carrier'],
            'network_type'      => $report['network_type'],
            'latency_ms'        => max(0, (int) round((strtotime($report['server_received_at']) - strtotime($report['device_created_at'])) * 1000)),
            'photos'            => $photosByReport[(int) $report['id']] ?? [],
        ];
    }

    json_response([
        'ok'          => true,
        'server_time' => now_sql(),
        'viewer'      => ['name' => $user['full_name'], 'role' => $user['role']],
        'stats'       => $stats,
        'count'       => count($out),
        'reports'     => $out,
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'      => false,
        'error'   => 'server_error',
        'message' => 'Unable to load incident reports.',
    ], 500);
}
