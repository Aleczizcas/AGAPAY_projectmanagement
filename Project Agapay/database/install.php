<?php
declare(strict_types=1);

/**
 * AGAPAY — one-click database installer (browser + CLI safe, idempotent).
 *
 *   Browser: http://localhost/Project%20Agapay/database/install.php
 *   CLI:     C:\xampp\php\php.exe "C:\xampp\htdocs\Project Agapay\database\install.php"
 *
 * Creates the agapay_db database, imports database/schema.sql, generates the
 * bcrypt password hashes for the seeded accounts, registers the two demo
 * carabiner units and seeds six realistic Biñan City sample reports.
 */

require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/sample_art.php';
require __DIR__ . '/../includes/schema_upgrade.php';

@set_time_limit(180);

$isCli = PHP_SAPI === 'cli';
$steps = [];
$warnings = [];
$fatal = null;

function step(string $label, bool $ok = true, string $detail = ''): void
{
    global $steps;
    $steps[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
}

$adminPassword    = 'Admin@2026';
$operatorPassword = 'Operator@2026';
$deviceTokens = [
    'AGAPAY-01' => 'agapay-demo-token-AGAPAY-01-7f3c9a12b6e84d05',
    'AGAPAY-02' => 'agapay-demo-token-AGAPAY-02-3d81f4c29a7b6e50',
];

try {
    /* --------------------------------------------------------------
     * 1. Create database if missing
     * ------------------------------------------------------------ */
    $root = new PDO(
        'mysql:host=' . AGAPAY_DB_HOST . ';port=' . AGAPAY_DB_PORT . ';charset=utf8mb4',
        AGAPAY_DB_USER,
        AGAPAY_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $root->exec('CREATE DATABASE IF NOT EXISTS `' . AGAPAY_DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    step('Database `' . AGAPAY_DB_NAME . '` ready');

    $pdo = new PDO(
        'mysql:host=' . AGAPAY_DB_HOST . ';port=' . AGAPAY_DB_PORT . ';dbname=' . AGAPAY_DB_NAME . ';charset=utf8mb4',
        AGAPAY_DB_USER,
        AGAPAY_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    /* --------------------------------------------------------------
     * 2. Import schema.sql
     * ------------------------------------------------------------ */
    $schemaPath = __DIR__ . '/schema.sql';
    if (!is_file($schemaPath)) {
        throw new RuntimeException('database/schema.sql is missing.');
    }
    $schemaSql = (string) file_get_contents($schemaPath);
    $schemaSql = preg_replace('/^\s*--.*$/m', '', $schemaSql) ?? '';
    $statements = array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $schemaSql) ?: []));
    $created = 0;
    foreach ($statements as $statement) {
        if ($statement === '') {
            continue;
        }
        $pdo->exec($statement);
        if (stripos($statement, 'CREATE TABLE') !== false) {
            $created++;
        }
    }
    step('Schema imported', true, $created . ' table definition(s) applied');

    /* --------------------------------------------------------------
     * 2b. Incremental columns (safe on an existing database)
     * ------------------------------------------------------------ */
    $columnLog = agapay_apply_schema_updates($pdo);
    step('Schema upgrades applied', true, $columnLog ? implode(', ', $columnLog) : 'all location / SIM columns already present');

    /* --------------------------------------------------------------
     * 3. Seed accounts (bcrypt hashes generated here, guaranteed login)
     * ------------------------------------------------------------ */
    $seedUsers = [
        ['erika', $adminPassword, 'Erika', 'admin'],
        ['jien', $operatorPassword, 'Jien', 'command_center'],
    ];
    $userStmt = $pdo->prepare(
        'INSERT INTO authorized_users (username, password_hash, full_name, role, is_active, created_at)
         VALUES (?, ?, ?, ?, 1, ?)
         ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), role = VALUES(role)'
    );
    foreach ($seedUsers as [$username, $password, $fullName, $role]) {
        $userStmt->execute([$username, password_hash($password, PASSWORD_BCRYPT), $fullName, $role, now_sql()]);
    }
    step('Seeded accounts', true, 'erika (Admin) + jien (Operator)');

    /* --------------------------------------------------------------
     * 4. Seed authorized carabiner devices
     * ------------------------------------------------------------ */
    $deviceStmt = $pdo->prepare(
        'INSERT INTO authorized_devices (device_code, device_label, api_token_hash, demo_plain_token, firmware_version, is_active, created_at)
         VALUES (?, ?, ?, ?, ?, 1, ?)
         ON DUPLICATE KEY UPDATE device_label = VALUES(device_label)'
    );
    foreach ($deviceTokens as $code => $token) {
        $label = $code === 'AGAPAY-01' ? 'AGAPAY Carabiner Unit 01 — Field Alpha' : 'AGAPAY Carabiner Unit 02 — Field Bravo';
        $deviceStmt->execute([$code, $label, hash('sha256', $token), $token, 'AGAPAY v1.0 (ESP32-S3)', now_sql()]);
    }
    step('Registered devices', true, implode(', ', array_keys($deviceTokens)));

    $devices = [];
    foreach ($pdo->query('SELECT id, device_code FROM authorized_devices') as $row) {
        $devices[$row['device_code']] = (int) $row['id'];
    }

    /* --------------------------------------------------------------
     * 5. Sample incident photos (generated PNG frames)
     * ------------------------------------------------------------ */
    $uploadDir = agapay_upload_dir();
    $photoCache = [];
    $photoPlan = [
        'police'  => ['Police Assistance', 2],
        'medical' => ['Medical Assistance', 1],
        'fire'    => ['Fire Assistance', 2],
    ];
    foreach ($photoPlan as $key => [$category, $count]) {
        for ($i = 1; $i <= $count; $i++) {
            $fileName = sprintf('seed-%s-%02d.png', $key, $i);
            $path = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
            if (!is_file($path)) {
                $binary = agapay_scene_png($category, $i);
                file_put_contents($path, $binary);
            }
            $size = (int) filesize($path);
            $photoCache[$key][$i] = [
                'file' => $fileName,
                'mime' => 'image/png',
                'size' => $size,
                'hash' => hash_file('sha256', $path),
            ];
        }
    }
    step('Generated sample incident photos', true, count($photoCache) * 2 . ' frames in uploads/incidents');

    /* --------------------------------------------------------------
     * 6. Seed six realistic Biñan City reports (only when empty)
     * ------------------------------------------------------------ */
    $existing = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn();
    $seededReports = 0;

    if ($existing === 0) {
        $now = time();
        $seeds = [
            [
                'device' => 'AGAPAY-01',
                'category' => 'Police Assistance',
                'method' => 'CAMERA',
                'gps' => true,
                'lat' => '14.3396000',
                'lng' => '121.0806000',
                'acc' => 3.40,
                'sats' => 11,
                'label' => 'Biñan City Hall, Brgy. Zapote',
                'time_source' => 'GNSS',
                'ago' => 38 * 60,
                'photos' => [['police', 1], ['police', 2]],
                'battery' => 87,
                'signal' => -71,
                'review' => ['Situation verified by duty operator. Patrol unit advised via radio for manual response.', 26 * 60],
            ],
            [
                'device' => 'AGAPAY-02',
                'category' => 'Medical Assistance',
                'method' => 'CAMERA',
                'gps' => true,
                'lat' => '14.3267000',
                'lng' => '121.0762000',
                'acc' => 4.10,
                'sats' => 9,
                'label' => 'Pavilion Mall Biñan, Brgy. San Antonio',
                'time_source' => 'GNSS',
                'ago' => 2 * 3600 + 12 * 60,
                'photos' => [['medical', 1]],
                'battery' => 64,
                'signal' => -83,
                'review' => null,
            ],
            [
                'device' => 'AGAPAY-01',
                'category' => 'Fire Assistance',
                'method' => 'CAMERA',
                'gps' => true,
                'lat' => '14.3348000',
                'lng' => '121.0865000',
                'acc' => 2.80,
                'sats' => 12,
                'label' => 'Brgy. Zapote, Biñan City',
                'time_source' => 'GNSS',
                'ago' => 5 * 3600 + 4 * 60,
                'photos' => [['fire', 1], ['fire', 2]],
                'battery' => 42,
                'signal' => -68,
                'review' => ['Photo evidence logged. Report forwarded to CDRRMO duty desk for manual assessment.', 4 * 3600],
            ],
            [
                'device' => 'AGAPAY-02',
                'category' => 'Medical Assistance',
                'method' => 'ONE_TOUCH_SOS',
                'gps' => true,
                'lat' => '14.3364000',
                'lng' => '121.0842000',
                'acc' => 5.20,
                'sats' => 8,
                'label' => 'PUP Biñan Campus, Brgy. Zapote',
                'time_source' => 'GNSS',
                'ago' => 26 * 3600,
                'photos' => [],
                'battery' => 55,
                'signal' => -90,
                'review' => null,
            ],
            [
                'device' => 'AGAPAY-01',
                'category' => 'Police Assistance',
                'method' => 'ONE_TOUCH_SOS',
                'gps' => false,
                'lat' => null,
                'lng' => null,
                'acc' => null,
                'sats' => null,
                'label' => null,
                'time_source' => 'RTC',
                'ago' => 30 * 3600,
                'photos' => [['police', 2]],
                'battery' => 71,
                'signal' => -96,
                'review' => ['No GNSS fix (indoor location). Operator called back the field team for manual verification.', 28 * 3600],
            ],
            [
                'device' => 'AGAPAY-02',
                'category' => 'Fire Assistance',
                'method' => 'ONE_TOUCH_SOS',
                'gps' => true,
                'lat' => '14.3422000',
                'lng' => '121.0807000',
                'acc' => 6.00,
                'sats' => 7,
                'label' => 'Brgy. Poblacion, Biñan City',
                'time_source' => 'GNSS',
                'ago' => 49 * 3600,
                'photos' => [],
                'battery' => 33,
                'signal' => -102,
                'review' => null,
            ],
        ];

        $reportStmt = $pdo->prepare(
            'INSERT INTO incident_reports
             (report_code, device_id, device_code, category, reporting_method, gps_available, latitude, longitude,
              gps_accuracy_m, gps_satellites, location_label, location_address, time_source, device_created_at,
              server_received_at, payload_bytes, processing_ms, battery_percent, signal_strength_dbm,
              cellular_network, sim_carrier, network_type, photo_count,
              status, review_note, reviewed_by, reviewed_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $photoStmt = $pdo->prepare(
            'INSERT INTO incident_photos (report_id, file_name, mime_type, byte_size, sha256, sort_order, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $adminId = (int) $pdo->query("SELECT id FROM authorized_users WHERE username = 'erika' LIMIT 1")->fetchColumn();

        foreach ($seeds as $index => $seed) {
            $receivedAt = $now - (int) $seed['ago'];
            $createdAt = $receivedAt - 4;
            $payload = 480;
            foreach ($seed['photos'] as [$key, $n]) {
                $payload += $photoCache[$key][$n]['size'];
            }
            $processingMs = 180 + ($index * 37) % 220;
            $reportCode = 'AGP-' . date('ymd', $receivedAt) . '-' . str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT);

            $reportStmt->execute([
                $reportCode,
                $devices[$seed['device']],
                $seed['device'],
                $seed['category'],
                $seed['method'],
                $seed['gps'] ? 1 : 0,
                $seed['lat'],
                $seed['lng'],
                $seed['acc'],
                $seed['sats'],
                $seed['label'],
                $seed['gps'] ? agapay_resolve_address((float) $seed['lat'], (float) $seed['lng']) : null,
                $seed['time_source'],
                date('Y-m-d H:i:s', $createdAt),
                date('Y-m-d H:i:s', $receivedAt),
                $payload,
                $processingMs,
                $seed['battery'],
                $seed['signal'],
                '4G LTE · Smart',
                $seed['device'] === 'AGAPAY-02' ? 'Globe LTE' : 'Smart LTE',
                '4G LTE',
                count($seed['photos']),
                $seed['review'] !== null ? 'REVIEWED' : 'CONFIRMED_RECEIVED',
                $seed['review'][0] ?? null,
                $seed['review'] !== null ? $adminId : null,
                $seed['review'] !== null ? date('Y-m-d H:i:s', $now - $seed['review'][1]) : null,
                date('Y-m-d H:i:s', $receivedAt),
            ]);
            $reportId = (int) $pdo->lastInsertId();

            foreach ($seed['photos'] as $order => [$key, $n]) {
                $photo = $photoCache[$key][$n];
                $photoStmt->execute([
                    $reportId,
                    $photo['file'],
                    $photo['mime'],
                    $photo['size'],
                    $photo['hash'],
                    $order,
                    date('Y-m-d H:i:s', $receivedAt),
                ]);
            }

            $pdo->prepare('UPDATE authorized_devices SET last_seen_at = ?, last_report_at = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s', $receivedAt), date('Y-m-d H:i:s', $receivedAt), $devices[$seed['device']]]);
            $seededReports++;
        }
        step('Seeded sample incident reports', true, $seededReports . ' reports across Police / Medical / Fire');
    } else {
        step('Sample incident reports', true, $existing . ' existing report(s) kept — seeding skipped');
    }

    /* --------------------------------------------------------------
     * 6b. Accounts, location backfill and SIM/data seed (idempotent)
     * ------------------------------------------------------------ */
    $seedLog = agapay_seed_updates($pdo);
    step('Applied account, location and SIM updates', true, $seedLog ? implode(' · ', $seedLog) : 'already up to date');

    /* --------------------------------------------------------------
     * 7. Protect the upload directory
     * ------------------------------------------------------------ */
    $htaccess = $uploadDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "# Incident photos are served only through view_photo.php\nRequire all denied\n");
    }
    $indexGuard = $uploadDir . DIRECTORY_SEPARATOR . 'index.html';
    if (!is_file($indexGuard)) {
        file_put_contents($indexGuard, "<!doctype html><title>403</title>Forbidden");
    }
    step('Protected uploads/incidents', true, 'direct HTTP access denied');

    /* --------------------------------------------------------------
     * 8. Demo tokens in the on-screen summary
     * ------------------------------------------------------------ */
    $counts = [
        'users'   => (int) $pdo->query('SELECT COUNT(*) FROM authorized_users')->fetchColumn(),
        'devices' => (int) $pdo->query('SELECT COUNT(*) FROM authorized_devices')->fetchColumn(),
        'reports' => (int) $pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn(),
        'photos'  => (int) $pdo->query('SELECT COUNT(*) FROM incident_photos')->fetchColumn(),
    ];
} catch (Throwable $e) {
    $fatal = $e->getMessage();
    step('Installation halted', false, $fatal);
}

if ($isCli) {
    echo "AGAPAY — database installer\n===========================\n";
    foreach ($steps as $s) {
        echo ($s['ok'] ? '[ OK ] ' : '[FAIL] ') . $s['label'] . ($s['detail'] !== '' ? ' — ' . $s['detail'] : '') . "\n";
    }
    if ($fatal === null) {
        echo "\nSetup complete. Sign in at ./login.php\n";
        echo "  erika (Admin)    / " . $adminPassword . "\n";
        echo "  jien  (Operator) / " . $operatorPassword . "\n";
    }
    exit($fatal === null ? 0 : 1);
}
?><!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AGAPAY · Database Setup</title>
<link rel="stylesheet" href="../assets/css/app.css">
</head>
<body class="plain-body">
<main class="auth-shell" style="align-items:flex-start;padding:48px 20px">
  <section class="auth-card" style="max-width:760px;width:100%">
    <div class="auth-brand">
      <span class="brand-mark">AG</span>
      <div>
        <h1>AGAPAY Database Setup</h1>
        <p>Biñan City CDRRMO · Emergency Incident Monitoring Portal</p>
      </div>
    </div>

    <?php if ($fatal !== null): ?>
      <div class="alert alert-danger" style="margin-top:20px">
        <strong>Setup failed.</strong> <?= e($fatal) ?><br>
        Make sure MySQL is running in the XAMPP Control Panel, then reload this page.
      </div>
    <?php else: ?>
      <div class="alert alert-success" style="margin-top:20px">
        <strong>Setup complete.</strong> The AGAPAY Command Center backend is ready.
      </div>
    <?php endif; ?>

    <ul class="setup-steps">
      <?php foreach ($steps as $s): ?>
        <li class="<?= $s['ok'] ? 'ok' : 'fail' ?>">
          <span class="setup-dot"><?= $s['ok'] ? '✓' : '✕' ?></span>
          <span><strong><?= e($s['label']) ?></strong><?php if ($s['detail'] !== ''): ?><em><?= e($s['detail']) ?></em><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($fatal === null): ?>
      <div class="setup-grid">
        <div>
          <h3>Sign-in accounts</h3>
          <table class="mini-table">
            <tr><th>Role</th><th>Username</th><th>Password</th></tr>
            <tr><td>Erika · Administrator</td><td><code>erika</code></td><td><code>Admin@2026</code></td></tr>
            <tr><td>Jien · Command Center</td><td><code>jien</code></td><td><code>Operator@2026</code></td></tr>
          </table>
        </div>
        <div>
          <h3>Demo device tokens</h3>
          <table class="mini-table">
            <tr><th>Device</th><th>API token</th></tr>
            <tr><td>AGAPAY-01</td><td><code><?= e($deviceTokens['AGAPAY-01']) ?></code></td></tr>
            <tr><td>AGAPAY-02</td><td><code><?= e($deviceTokens['AGAPAY-02']) ?></code></td></tr>
          </table>
        </div>
      </div>

      <div class="setup-counts">
        <span><strong><?= $counts['users'] ?></strong> accounts</span>
        <span><strong><?= $counts['devices'] ?></strong> carabiner units</span>
        <span><strong><?= $counts['reports'] ?></strong> reports</span>
        <span><strong><?= $counts['photos'] ?></strong> photos</span>
      </div>

      <div class="alert alert-warn" style="margin-top:18px">
        <strong>Security reminder:</strong> delete or protect <code>database/install.php</code> after the
        demonstration environment is finalized.
      </div>

      <div class="row-gap" style="margin-top:22px">
        <a class="btn btn-primary btn-lg" href="../login.php">Go to Login</a>
        <a class="btn btn-ghost" href="../dashboard.php">Open Dashboard</a>
      </div>
    <?php else: ?>
      <div class="row-gap" style="margin-top:22px">
        <a class="btn btn-primary" href="./install.php">Retry Setup</a>
      </div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
