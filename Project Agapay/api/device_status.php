<?php
declare(strict_types=1);

/**
 * AGAPAY — SIM card, cellular network and mobile data status endpoint.
 *
 * GET  ./api/device_status.php
 *      Session authenticated. Returns the live SIM / network / data-usage
 *      snapshot for every registered carabiner unit (dashboard panel and the
 *      virtual device panel both poll this).
 *
 * POST ./api/device_status.php   (application/json, X-CSRF-Token required)
 *      Administrator only. Updates a unit's SIM + network state or resets its
 *      data-usage counter.
 *
 *      {"action":"update","device_code":"AGAPAY-01","sim_status":"ACTIVE",
 *       "sim_number":"0917-XXX-1024","sim_carrier":"Smart LTE",
 *       "network_type":"4G LTE","network_status":"CONNECTED",
 *       "signal_strength_dbm":-68,"data_allowance_mb":500}
 *      {"action":"reset_usage","device_code":"AGAPAY-01"}
 */

require_once __DIR__ . '/../includes/config.php';

const AGAPAY_SIM_STATES     = ['ACTIVE', 'NO_SIM', 'SIM_ERROR'];
const AGAPAY_NETWORK_STATES = ['CONNECTED', 'WEAK', 'OFFLINE'];
const AGAPAY_CARRIERS       = ['Smart LTE', 'Globe LTE', 'DITO 4G'];

/** Normalised device payload for the UI. */
function agapay_device_payload(array $row): array
{
    $used = (int) $row['data_usage_bytes'];
    $allowance = max(1, (int) $row['data_allowance_mb']);
    $usedMb = $used / 1048576;
    return [
        'code'                => (string) $row['device_code'],
        'label'               => (string) $row['device_label'],
        'active'              => (int) $row['is_active'] === 1,
        'sim_status'          => (string) $row['sim_status'],
        'sim_status_label'    => agapay_sim_label((string) $row['sim_status']),
        'sim_number'          => $row['sim_number'] !== null ? (string) $row['sim_number'] : '',
        'sim_carrier'         => (string) $row['sim_carrier'],
        'network_type'        => (string) $row['network_type'],
        'network_status'      => (string) $row['network_status'],
        'network_status_label'=> agapay_network_label((string) $row['network_status'], (string) $row['network_type']),
        'signal_strength_dbm' => (int) $row['signal_strength_dbm'],
        'signal_bars'         => agapay_signal_bars((int) $row['signal_strength_dbm']),
        'data_usage_bytes'    => $used,
        'data_usage_human'    => agapay_format_bytes($used),
        'data_allowance_mb'   => $allowance,
        'data_usage_mb'       => round($usedMb, 2),
        'data_usage_percent'  => min(100, (int) round($usedMb / $allowance * 100)),
        'last_seen_at'        => $row['last_seen_at'],
        'last_report_at'      => $row['last_report_at'],
        'report_count'        => isset($row['report_count']) ? (int) $row['report_count'] : 0,
    ];
}

/** Loads every registered unit (optionally one) with its report count. */
function agapay_load_devices(PDO $pdo, ?string $deviceCode = null): array
{
    $sql = 'SELECT d.*, COUNT(r.id) AS report_count
            FROM authorized_devices d
            LEFT JOIN incident_reports r ON r.device_id = d.id';
    $params = [];
    if ($deviceCode !== null) {
        $sql .= ' WHERE d.device_code = ?';
        $params[] = $deviceCode;
    }
    $sql .= ' GROUP BY d.id ORDER BY d.device_code';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

if (!is_post()) {
    $user = require_login_api();
    try {
        $pdo = db();
        $devices = array_map('agapay_device_payload', agapay_load_devices($pdo));
        $totalUsage = 0;
        foreach ($devices as $device) {
            $totalUsage += $device['data_usage_bytes'];
        }
        json_response([
            'ok'          => true,
            'server_time' => now_sql(),
            'viewer'      => ['name' => $user['full_name'], 'role' => $user['role']],
            'count'       => count($devices),
            'total_data_usage_bytes' => $totalUsage,
            'devices'     => $devices,
        ]);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => 'server_error', 'message' => 'Unable to load device status.'], 500);
    }
}

/* ---------------------------------------------------------------------
 * POST — administrator updates
 * ------------------------------------------------------------------ */
$user = require_admin_api();

$csrfHeader = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!csrf_valid($csrfHeader)) {
    json_response(['ok' => false, 'error' => 'csrf_invalid', 'message' => 'Security token expired. Reload the page.'], 403);
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    json_response(['ok' => false, 'error' => 'invalid_body', 'message' => 'Expected a JSON body.'], 400);
}

$action = (string) ($body['action'] ?? 'update');
$deviceCode = trim((string) ($body['device_code'] ?? ''));
if ($deviceCode === '') {
    json_response(['ok' => false, 'error' => 'missing_device', 'message' => 'device_code is required.'], 422);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM authorized_devices WHERE device_code = ? LIMIT 1');
    $stmt->execute([$deviceCode]);
    $device = $stmt->fetch();
    if (!$device) {
        json_response(['ok' => false, 'error' => 'not_found', 'message' => 'Unknown device code.'], 404);
    }

    if ($action === 'reset_usage') {
        $pdo->prepare('UPDATE authorized_devices SET data_usage_bytes = 0 WHERE id = ?')->execute([(int) $device['id']]);
        audit_log('device_data_reset', 'Data usage reset for ' . $deviceCode);
        $row = agapay_load_devices($pdo, $deviceCode)[0] ?? $device;
        json_response(['ok' => true, 'message' => 'Data usage counter reset for ' . $deviceCode . '.', 'device' => agapay_device_payload($row)]);
    }

    if ($action !== 'update') {
        json_response(['ok' => false, 'error' => 'invalid_action', 'message' => 'Unknown action.'], 422);
    }

    $simStatus = strtoupper(trim((string) ($body['sim_status'] ?? $device['sim_status'])));
    if (!in_array($simStatus, AGAPAY_SIM_STATES, true)) {
        $simStatus = (string) $device['sim_status'];
    }
    $networkStatus = strtoupper(trim((string) ($body['network_status'] ?? $device['network_status'])));
    if (!in_array($networkStatus, AGAPAY_NETWORK_STATES, true)) {
        $networkStatus = (string) $device['network_status'];
    }
    $carrier = trim((string) ($body['sim_carrier'] ?? $device['sim_carrier']));
    if (!in_array($carrier, AGAPAY_CARRIERS, true)) {
        $carrier = (string) $device['sim_carrier'];
    }
    $networkType = substr(trim((string) ($body['network_type'] ?? $device['network_type'])), 0, 30);
    if ($networkType === '') {
        $networkType = (string) $device['network_type'];
    }
    $simNumber = array_key_exists('sim_number', $body)
        ? substr(trim((string) $body['sim_number']), 0, 30)
        : (string) ($device['sim_number'] ?? '');

    $signal = array_key_exists('signal_strength_dbm', $body) && is_numeric($body['signal_strength_dbm'])
        ? max(-140, min(0, (int) $body['signal_strength_dbm']))
        : (int) $device['signal_strength_dbm'];

    $allowance = array_key_exists('data_allowance_mb', $body) && is_numeric($body['data_allowance_mb'])
        ? max(1, min(102400, (int) $body['data_allowance_mb']))
        : (int) $device['data_allowance_mb'];

    $pdo->prepare(
        'UPDATE authorized_devices
         SET sim_status = ?, sim_number = ?, sim_carrier = ?, network_type = ?,
             network_status = ?, signal_strength_dbm = ?, data_allowance_mb = ?
         WHERE id = ?'
    )->execute([$simStatus, $simNumber !== '' ? $simNumber : null, $carrier, $networkType, $networkStatus, $signal, $allowance, (int) $device['id']]);

    audit_log('device_sim_updated', $deviceCode . ' · ' . $simStatus . ' · ' . $carrier . ' · ' . $networkStatus);

    $row = agapay_load_devices($pdo, $deviceCode)[0] ?? $device;
    json_response([
        'ok'      => true,
        'message' => 'SIM and cellular state updated for ' . $deviceCode . '.',
        'device'  => agapay_device_payload($row),
    ]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => 'server_error', 'message' => 'Unable to update device status.'], 500);
}
