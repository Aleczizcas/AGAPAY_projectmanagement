<?php
declare(strict_types=1);

/**
 * AGAPAY — core bootstrap
 * Biñan City Disaster Risk Reduction and Management Office (CDRRMO)
 *
 * Loaded by every page and API endpoint. Provides the hardened session,
 * PDO connection, CSRF helpers, authentication helpers and audit logging.
 */

if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
    session_name('AGAPAYSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

date_default_timezone_set('Asia/Manila');

const AGAPAY_APP_NAME       = 'AGAPAY';
const AGAPAY_ORG_NAME       = 'Biñan City Disaster Risk Reduction and Management Office';
const AGAPAY_ORG_SHORT      = 'Biñan City CDRRMO';
const AGAPAY_DB_HOST        = '127.0.0.1';
const AGAPAY_DB_PORT        = 3306;
const AGAPAY_DB_NAME        = 'agapay_db';
const AGAPAY_DB_USER        = 'root';
const AGAPAY_DB_PASS        = '';
const AGAPAY_DISPLAY_TZ     = 'Asia/Manila';
const AGAPAY_MAX_PHOTO_BYTES = 5 * 1024 * 1024; // 5 MB per photo
const AGAPAY_MAX_PHOTOS      = 6;

const AGAPAY_CATEGORIES = ['Police Assistance', 'Medical Assistance', 'Fire Assistance'];
const AGAPAY_METHODS    = ['CAMERA', 'ONE_TOUCH_SOS'];
const AGAPAY_TIME_SOURCES = ['GNSS', 'RTC'];

const AGAPAY_CATEGORY_COLORS = [
    'Police Assistance'  => '#3B82F6',
    'Medical Assistance' => '#10B981',
    'Fire Assistance'    => '#EF4444',
];

/** Absolute path to the protected incident photo directory. */
function agapay_upload_dir(): string
{
    $dir = __DIR__ . '/../uploads/incidents';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return realpath($dir) ?: $dir;
}

/**
 * Shared PDO connection (singleton).
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . AGAPAY_DB_HOST . ';port=' . AGAPAY_DB_PORT . ';dbname=' . AGAPAY_DB_NAME . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, AGAPAY_DB_USER, AGAPAY_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+08:00'");
    } catch (PDOException $e) {
        throw new RuntimeException(
            'Database connection failed. Start MySQL in the XAMPP Control Panel and run database/install.php first.',
            0,
            $e
        );
    }
    return $pdo;
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function is_post(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function client_agent(): string
{
    return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 255);
}

function now_sql(): string
{
    return (string) date('Y-m-d H:i:s');
}

/* ---------------------------------------------------------------------
 * Flash messages
 * ------------------------------------------------------------------ */
function flash_set(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function flash_all(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return is_array($messages) ? $messages : [];
}

/* ---------------------------------------------------------------------
 * CSRF
 * ------------------------------------------------------------------ */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(?string $token): bool
{
    return is_string($token) && $token !== '' && !empty($_SESSION['_csrf']) && hash_equals((string) $_SESSION['_csrf'], $token);
}

/* ---------------------------------------------------------------------
 * Authentication helpers
 * ------------------------------------------------------------------ */
function current_user(): ?array
{
    static $cached = null;
    static $resolved = false;

    if ($resolved) {
        return $cached;
    }
    $resolved = true;

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return null;
    }
    try {
        $stmt = db()->prepare('SELECT id, username, full_name, role, is_active, last_login_at, created_at FROM authorized_users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
    } catch (RuntimeException $e) {
        return null;
    }

    if (!$user || (int) $user['is_active'] !== 1) {
        unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_role']);
        return null;
    }
    $cached = $user;
    return $cached;
}

function is_admin(): bool
{
    $user = current_user();
    return $user !== null && $user['role'] === 'admin';
}

function require_login(?string $requiredRole = null): array
{
    $user = current_user();
    if ($user === null) {
        $next = rawurlencode($_SERVER['REQUEST_URI'] ?? './dashboard.php');
        redirect('./login.php?next=' . $next);
    }
    if ($requiredRole === 'admin' && $user['role'] !== 'admin') {
        http_response_code(403);
        require __DIR__ . '/forbidden.php';
        exit;
    }
    return $user;
}

function require_login_api(): array
{
    $user = current_user();
    if ($user === null) {
        json_response(['error' => 'unauthenticated', 'message' => 'Session expired. Please sign in again.'], 401);
    }
    return $user;
}

function require_admin_api(): array
{
    $user = require_login_api();
    if ($user['role'] !== 'admin') {
        json_response(['error' => 'forbidden', 'message' => 'Administrator role required.'], 403);
    }
    return $user;
}

/* ---------------------------------------------------------------------
 * JSON responses
 * ------------------------------------------------------------------ */
function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------------------------------------------------------------
 * Audit log
 * ------------------------------------------------------------------ */
function audit_log(string $eventType, ?string $details = null, ?string $username = null, ?int $userId = null): void
{
    try {
        $user = current_user();
        if ($username === null && $user !== null) {
            $username = $user['username'];
        }
        if ($userId === null && $user !== null) {
            $userId = (int) $user['id'];
        }
        $stmt = db()->prepare(
            'INSERT INTO auth_audit_logs (event_type, username, user_id, ip_address, user_agent, details, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            substr($eventType, 0, 40),
            $username !== null ? substr($username, 0, 60) : null,
            $userId,
            client_ip(),
            client_agent(),
            $details !== null ? substr($details, 0, 255) : null,
            now_sql(),
        ]);
    } catch (Throwable $e) {
        // Audit logging must never break a request.
    }
}

/* ---------------------------------------------------------------------
 * Formatting helpers
 * ------------------------------------------------------------------ */
function fmt_dt(?string $value, string $format = 'M j, Y g:i:s A'): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $ts = strtotime($value);
    return $ts === false ? '—' : date($format, $ts);
}

function fmt_coords(?string $lat, ?string $lng): string
{
    if ($lat === null || $lng === null || $lat === '' || $lng === '') {
        return '';
    }
    return number_format((float) $lat, 6, '.', '') . ', ' . number_format((float) $lng, 6, '.', '');
}

function category_class(string $category): string
{
    return match ($category) {
        'Police Assistance'  => 'cat-police',
        'Medical Assistance' => 'cat-medical',
        'Fire Assistance'    => 'cat-fire',
        default              => 'cat-unknown',
    };
}

function category_short(string $category): string
{
    return match ($category) {
        'Police Assistance'  => 'POLICE',
        'Medical Assistance' => 'MEDICAL',
        'Fire Assistance'    => 'FIRE',
        default              => 'UNKNOWN',
    };
}

/** Human-friendly relative time, used by the live feed. */
function time_ago(?string $datetime): string
{
    if (!$datetime) {
        return '—';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '—';
    }
    $diff = time() - $ts;
    if ($diff < 5) {
        return 'just now';
    }
    if ($diff < 60) {
        return $diff . 's ago';
    }
    if ($diff < 3600) {
        return (int) floor($diff / 60) . 'm ago';
    }
    if ($diff < 86400) {
        return (int) floor($diff / 3600) . 'h ago';
    }
    return date('M j', $ts);
}

/* ---------------------------------------------------------------------
 * Specific location resolution (Biñan City)
 *
 * AGAPAY stores a human-readable location for every report that has a
 * valid GNSS fix. Resolution order:
 *   1. the location_address explicitly sent by the device (operator typed
 *      or selected preset) — sanitised and stored as-is;
 *   2. the built-in Biñan City landmark / barangay lookup table, which is
 *      instant and works with no internet connection during the demo;
 *   3. OpenStreetMap Nominatim reverse geocoding (3 s timeout, valid
 *      User-Agent) for coordinates outside the local lookup radius;
 *   4. the nearest barangay centroid, then city-level fallback.
 * Reports without a fix never receive an address.
 * ------------------------------------------------------------------ */
const AGAPAY_BINAN_CENTER = ['lat' => 14.3422, 'lng' => 121.0807];

/** Landmark table: [label, barangay, latitude, longitude]. */
const AGAPAY_LANDMARKS = [
    ['Biñan City Hall', 'Brgy. Zapote', 14.3396, 121.0806],
    ['PUP Biñan Campus', 'Brgy. Zapote', 14.3364, 121.0842],
    ['Biñan Public Market', 'Brgy. Poblacion', 14.3352, 121.0806],
    ['Pavilion Mall Biñan', 'Brgy. San Antonio', 14.3267, 121.0762],
    ['Alonte Sports Arena', 'Brgy. Zapote', 14.3335, 121.0812],
    ['Brgy. Canlalay Highway', 'Brgy. Canlalay', 14.3437, 121.0735],
    ['Southwoods / San Francisco', 'Brgy. San Francisco', 14.3210, 121.0555],
    ['Brgy. Poblacion Plaza', 'Brgy. Poblacion', 14.3422, 121.0807],
    ['Brgy. Zapote National Highway', 'Brgy. Zapote', 14.3348, 121.0865],
    ['Brgy. Tubigan', 'Brgy. Tubigan', 14.3287, 121.0742],
    ['Brgy. San Antonio', 'Brgy. San Antonio', 14.3260, 121.0770],
    ['Brgy. Malamig', 'Brgy. Malamig', 14.3115, 121.0810],
    ['Brgy. Platero', 'Brgy. Platero', 14.3050, 121.0930],
    ['Brgy. Dela Paz', 'Brgy. Dela Paz', 14.3455, 121.0890],
    ['Brgy. Sto. Domingo', 'Brgy. Sto. Domingo', 14.3410, 121.0620],
    ['Brgy. San Jose', 'Brgy. San Jose', 14.3480, 121.0680],
    ['Brgy. Loma', 'Brgy. Loma', 14.3300, 121.0640],
    ['Brgy. Langkiwa', 'Brgy. Langkiwa', 14.3180, 121.0660],
    ['Brgy. Timbao', 'Brgy. Timbao', 14.3130, 121.0720],
    ['Brgy. Bungahan', 'Brgy. Bungahan', 14.3020, 121.0650],
    ['Brgy. Malaban', 'Brgy. Malaban', 14.2980, 121.0810],
    ['Brgy. Soro-soro', 'Brgy. Soro-soro', 14.3230, 121.0900],
];

/** Great-circle distance in kilometres. */
function agapay_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earth = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Instant offline lookup: nearest Biñan landmark within $radiusKm, formatted
 * as "Landmark, Brgy. X, Biñan City, Laguna". Returns null outside the radius.
 */
function agapay_local_address(?float $lat, ?float $lng, float $radiusKm = 2.5): ?string
{
    if ($lat === null || $lng === null) {
        return null;
    }
    $best = null;
    $bestKm = INF;
    foreach (AGAPAY_LANDMARKS as [$label, $barangay, $lLat, $lLng]) {
        $km = agapay_haversine_km($lat, $lng, (float) $lLat, (float) $lLng);
        if ($km < $bestKm) {
            $bestKm = $km;
            $best = [$label, $barangay];
        }
    }
    if ($best === null || $bestKm > $radiusKm) {
        return null;
    }
    return $best[0] . ', ' . $best[1] . ', Biñan City, Laguna';
}

/** Nearest barangay name only (used as the city-level fallback). */
function agapay_nearest_barangay(?float $lat, ?float $lng): ?string
{
    if ($lat === null || $lng === null) {
        return null;
    }
    $best = null;
    $bestKm = INF;
    foreach (AGAPAY_LANDMARKS as [, $barangay, $lLat, $lLng]) {
        $km = agapay_haversine_km($lat, $lng, (float) $lLat, (float) $lLng);
        if ($km < $bestKm) {
            $bestKm = $km;
            $best = $barangay;
        }
    }
    return $best;
}

/**
 * OpenStreetMap Nominatim reverse geocoding with a short timeout and an
 * identifying User-Agent, as required by their usage policy.
 */
function agapay_nominatim_address(float $lat, float $lng, int $timeoutSeconds = 3): ?string
{
    $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&zoom=18&addressdetails=1&lat='
        . rawurlencode(number_format($lat, 7, '.', ''))
        . '&lon=' . rawurlencode(number_format($lng, 7, '.', ''));
    $agent = 'AGAPAY-CDRRMO-Binan/1.0 (Biñan City DRRMO thesis prototype; contact: cdrrmo@binan.gov.ph)';

    $raw = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => $agent,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);
            $result = curl_exec($ch);
            if (is_string($result)) {
                $raw = $result;
            }
            curl_close($ch);
        }
    }
    if ($raw === null) {
        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $timeoutSeconds,
                'header'        => "User-Agent: $agent\r\nAccept: application/json\r\n",
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if (is_string($result)) {
            $raw = $result;
        }
    }
    if ($raw === null || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || isset($data['error'])) {
        return null;
    }
    $a = is_array($data['address'] ?? null) ? $data['address'] : [];

    $city = (string) ($a['city'] ?? $a['town'] ?? $a['municipality'] ?? 'Biñan City');
    $province = (string) ($a['state'] ?? $a['province'] ?? 'Laguna');
    $barangay = (string) ($a['suburb'] ?? $a['village'] ?? $a['neighbourhood'] ?? $a['quarter'] ?? '');
    if ($barangay !== '' && stripos($barangay, 'brgy') !== 0) {
        $barangay = 'Brgy. ' . $barangay;
    }
    $street = trim((string) ($a['road'] ?? $a['pedestrian'] ?? $a['footway'] ?? ''));
    $house = trim((string) ($a['house_number'] ?? ''));
    if ($street !== '' && $house !== '') {
        $street = $house . ' ' . $street;
    }
    $landmark = trim((string) ($a['amenity'] ?? $a['building'] ?? $a['shop'] ?? $a['leisure'] ?? ''));
    $landmark = $landmark !== '' ? ucwords(str_replace('_', ' ', $landmark)) : '';

    $parts = array_values(array_filter([$landmark, $street, $barangay, $city, $province], static fn(string $p): bool => $p !== ''));
    if (!$parts) {
        $display = trim((string) ($data['display_name'] ?? ''));
        return $display !== '' ? substr($display, 0, 255) : null;
    }
    return substr(implode(', ', $parts), 0, 255);
}

/** Full resolution pipeline used by api/submit_report.php. */
function agapay_resolve_address(?float $lat, ?float $lng): ?string
{
    if ($lat === null || $lng === null) {
        return null;
    }
    $local = agapay_local_address($lat, $lng);
    if ($local !== null) {
        return $local;
    }
    $remote = agapay_nominatim_address($lat, $lng);
    if ($remote !== null) {
        return $remote;
    }
    $barangay = agapay_nearest_barangay($lat, $lng);
    return $barangay !== null
        ? $barangay . ', Biñan City, Laguna'
        : 'Biñan City, Laguna (approx. ' . number_format($lat, 4, '.', '') . ', ' . number_format($lng, 4, '.', '') . ')';
}

/** Sanitises a device-supplied address string. */
function agapay_sanitize_address(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $clean = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');
    $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $clean) ?? '';
    if ($clean === '') {
        return null;
    }
    return mb_substr($clean, 0, 255);
}

/* ---------------------------------------------------------------------
 * Cellular / data usage helpers
 * ------------------------------------------------------------------ */
function agapay_format_bytes(int $bytes, int $precision = 2): string
{
    if ($bytes <= 0) {
        return '0 KB';
    }
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, max(0, $precision - 1)) . ' KB';
    }
    if ($bytes < 1073741824) {
        return number_format($bytes / 1048576, $precision) . ' MB';
    }
    return number_format($bytes / 1073741824, $precision) . ' GB';
}

/** Maps a dBm reading to a 0–4 bar meter. */
function agapay_signal_bars(?int $dbm): int
{
    if ($dbm === null) {
        return 0;
    }
    if ($dbm >= -70) {
        return 4;
    }
    if ($dbm >= -85) {
        return 3;
    }
    if ($dbm >= -100) {
        return 2;
    }
    if ($dbm >= -110) {
        return 1;
    }
    return 0;
}

function agapay_network_label(string $status, string $type = '4G LTE'): string
{
    return match ($status) {
        'CONNECTED' => $type . ' Connected',
        'WEAK'      => 'Weak Signal',
        'OFFLINE'   => 'Offline',
        default     => 'Unknown',
    };
}

function agapay_sim_label(string $status): string
{
    return match ($status) {
        'ACTIVE'    => 'SIM Active',
        'NO_SIM'    => 'No SIM',
        'SIM_ERROR' => 'SIM Error',
        default     => 'Unknown',
    };
}
