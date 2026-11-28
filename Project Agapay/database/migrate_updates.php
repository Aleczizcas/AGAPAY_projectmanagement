<?php
declare(strict_types=1);

/**
 * AGAPAY — idempotent upgrade script for an existing agapay_db.
 *
 *   Browser: http://localhost/Project%20Agapay/database/migrate_updates.php
 *   CLI:     C:\xampp\php\php.exe "C:\xampp\htdocs\Project Agapay\database\migrate_updates.php"
 *
 * Applies the location + SIM/cellular/data-usage upgrades:
 *   1. adds incident_reports.location_address, sim_carrier, network_type
 *   2. adds the authorized_devices SIM / network / data-usage columns
 *   3. renames the legacy admin → erika and operator1 → jien accounts
 *   4. resolves a specific Biñan City address for every existing report with a
 *      GNSS fix (the intentional GPS-unavailable report stays blank)
 *   5. seeds realistic SIM / network / mobile-data values per carabiner unit
 *
 * Safe to run repeatedly — nothing is duplicated.
 */

require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/schema_upgrade.php';

@set_time_limit(120);

$isCli = PHP_SAPI === 'cli';
$log = [];
$fatal = null;

try {
    $pdo = db();

    $columns = agapay_apply_schema_updates($pdo);
    $log[] = [
        'label'  => 'Schema columns',
        'detail' => $columns ? implode(', ', $columns) : 'already present — nothing to add',
    ];

    $seeds = agapay_seed_updates($pdo);
    $log[] = [
        'label'  => 'Accounts, addresses & SIM state',
        'detail' => $seeds ? implode(' · ', $seeds) : 'already up to date',
    ];

    $reportCount = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn();
    $withAddress = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE gps_available = 1 AND location_address IS NOT NULL AND location_address <> \'\'')->fetchColumn();
    $noFix = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE gps_available = 0')->fetchColumn();
    $log[] = [
        'label'  => 'Report location coverage',
        'detail' => $withAddress . ' of ' . $reportCount . ' report(s) carry a specific address · ' . $noFix . ' GPS-unavailable report(s) intentionally blank',
    ];

    $devices = $pdo->query(
        'SELECT device_code, sim_status, sim_carrier, network_status, signal_strength_dbm,
                data_usage_bytes, data_allowance_mb, sim_number
         FROM authorized_devices ORDER BY device_code'
    )->fetchAll();
    foreach ($devices as $device) {
        $log[] = [
            'label'  => 'Unit ' . $device['device_code'],
            'detail' => agapay_sim_label((string) $device['sim_status']) . ' · ' . $device['sim_carrier']
                . ' · ' . agapay_network_label((string) $device['network_status'])
                . ' · ' . (int) $device['signal_strength_dbm'] . ' dBm'
                . ' · ' . agapay_format_bytes((int) $device['data_usage_bytes'])
                . ' / ' . (int) $device['data_allowance_mb'] . ' MB'
                . ($device['sim_number'] ? ' · ' . $device['sim_number'] : ''),
        ];
    }

    $accounts = $pdo->query('SELECT username, full_name, role FROM authorized_users ORDER BY role, username')->fetchAll();
} catch (Throwable $e) {
    $fatal = $e->getMessage();
}

if ($isCli) {
    echo "AGAPAY — upgrade: location, categories, accounts, SIM & data usage\n";
    echo "==================================================================\n";
    foreach ($log as $entry) {
        echo '[ OK ] ' . $entry['label'] . ' — ' . $entry['detail'] . "\n";
    }
    if ($fatal !== null) {
        echo '[FAIL] ' . $fatal . "\n";
        exit(1);
    }
    echo "\nAccounts:\n";
    foreach ($accounts ?? [] as $account) {
        echo '  ' . $account['username'] . ' · ' . $account['full_name'] . ' · ' . $account['role'] . "\n";
    }
    echo "\nMigration complete. Sign in with erika / Admin@2026 or jien / Operator@2026.\n";
    exit(0);
}
?><!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AGAPAY · Database Migration</title>
<link rel="stylesheet" href="../assets/css/app.css">
</head>
<body class="plain-body">
<main class="auth-shell" style="align-items:flex-start;padding:48px 20px">
  <section class="auth-card" style="max-width:820px;width:100%">
    <div class="auth-brand">
      <span class="brand-mark">AG</span>
      <div>
        <h1>AGAPAY Database Migration</h1>
        <p>Specific locations · SIM &amp; cellular telemetry · Erika &amp; Jien accounts</p>
      </div>
    </div>

    <?php if ($fatal !== null): ?>
      <div class="alert alert-danger" style="margin-top:20px">
        <strong>Migration failed.</strong> <?= e($fatal) ?><br>
        Make sure MySQL is running in the XAMPP Control Panel, then reload this page.
      </div>
    <?php else: ?>
      <div class="alert alert-success" style="margin-top:20px">
        <strong>Migration complete.</strong> All upgrades are applied and idempotent — you can safely reload this page.
      </div>
    <?php endif; ?>

    <ul class="setup-steps">
      <?php foreach ($log as $entry): ?>
        <li class="ok">
          <span class="setup-dot">✓</span>
          <span><strong><?= e($entry['label']) ?></strong><em><?= e($entry['detail']) ?></em></span>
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
          <h3>Registered units</h3>
          <table class="mini-table">
            <tr><th>Unit</th><th>SIM</th><th>Data</th></tr>
            <?php foreach ($devices as $device): ?>
              <tr>
                <td><?= e($device['device_code']) ?></td>
                <td><?= e($device['sim_carrier']) ?></td>
                <td><?= e(agapay_format_bytes((int) $device['data_usage_bytes'])) ?> / <?= (int) $device['data_allowance_mb'] ?> MB</td>
              </tr>
            <?php endforeach; ?>
          </table>
        </div>
      </div>

      <div class="alert alert-warn" style="margin-top:18px">
        <strong>Security reminder:</strong> delete or protect <code>database/migrate_updates.php</code> and
        <code>database/install.php</code> after the demonstration environment is finalized.
      </div>

      <div class="row-gap" style="margin-top:22px">
        <a class="btn btn-primary btn-lg" href="../login.php">Go to Login</a>
        <a class="btn btn-ghost" href="../dashboard.php">Open Dashboard</a>
      </div>
    <?php else: ?>
      <div class="row-gap" style="margin-top:22px">
        <a class="btn btn-primary" href="./migrate_updates.php">Retry Migration</a>
      </div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
