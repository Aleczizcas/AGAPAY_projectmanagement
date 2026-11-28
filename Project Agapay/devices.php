<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

if ($AGAPAY_USER['role'] !== 'admin') {
    http_response_code(403);
    require __DIR__ . '/includes/forbidden.php';
    exit;
}

$pdo = db();
$errors = [];

if (is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    if (!csrf_valid((string) ($_POST['_csrf'] ?? ''))) {
        $errors[] = 'Security token expired. Reload the page and try again.';
    } else {
        try {
            if ($action === 'register') {
                $code = strtoupper(trim((string) ($_POST['device_code'] ?? '')));
                $label = trim((string) ($_POST['device_label'] ?? ''));

                if (!preg_match('/^[A-Z0-9-]{3,40}$/', $code)) {
                    $errors[] = 'Device code must be 3–40 characters (letters, numbers, dash), e.g. AGAPAY-03.';
                }
                if ($label === '' || mb_strlen($label) > 120) {
                    $errors[] = 'A unit label is required (maximum 120 characters).';
                }
                if (!$errors) {
                    $check = $pdo->prepare('SELECT id FROM authorized_devices WHERE device_code = ? LIMIT 1');
                    $check->execute([$code]);
                    if ($check->fetch()) {
                        $errors[] = 'That device code is already registered.';
                    } else {
                        $token = 'agapay_' . bin2hex(random_bytes(20));
                        $stmt = $pdo->prepare(
                            'INSERT INTO authorized_devices (device_code, device_label, api_token_hash, demo_plain_token, firmware_version, is_active, created_at)
                             VALUES (?, ?, ?, ?, ?, 1, ?)'
                        );
                        $stmt->execute([$code, $label, hash('sha256', $token), $token, 'AGAPAY v1.0 (ESP32-S3)', now_sql()]);
                        audit_log('device_registered', 'Registered unit ' . $code);
                        flash_set('success', 'Unit ' . $code . ' registered. API token (shown once): ' . $token);
                        redirect('./devices.php');
                    }
                }
            } elseif ($action === 'toggle') {
                $id = (int) ($_POST['device_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT device_code, is_active FROM authorized_devices WHERE id = ? LIMIT 1');
                $stmt->execute([$id]);
                $device = $stmt->fetch();
                if (!$device) {
                    $errors[] = 'Device not found.';
                } else {
                    $newState = (int) $device['is_active'] === 1 ? 0 : 1;
                    $pdo->prepare('UPDATE authorized_devices SET is_active = ? WHERE id = ?')->execute([$newState, $id]);
                    audit_log('device_status_changed', $device['device_code'] . ' → ' . ($newState ? 'active' : 'inactive'));
                    flash_set('success', 'Unit ' . $device['device_code'] . ' is now ' . ($newState ? 'active' : 'inactive') . '.');
                    redirect('./devices.php');
                }
            } elseif ($action === 'sim' || $action === 'reset_usage') {
                $id = (int) ($_POST['device_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT * FROM authorized_devices WHERE id = ? LIMIT 1');
                $stmt->execute([$id]);
                $device = $stmt->fetch();
                if (!$device) {
                    $errors[] = 'Device not found.';
                } elseif ($action === 'reset_usage') {
                    $pdo->prepare('UPDATE authorized_devices SET data_usage_bytes = 0 WHERE id = ?')->execute([$id]);
                    audit_log('device_data_reset', 'Data usage reset for ' . $device['device_code']);
                    flash_set('success', 'Mobile data usage counter reset for ' . $device['device_code'] . '.');
                    redirect('./devices.php#sim-config');
                } else {
                    $simStatus = strtoupper(trim((string) ($_POST['sim_status'] ?? 'ACTIVE')));
                    $networkStatus = strtoupper(trim((string) ($_POST['network_status'] ?? 'CONNECTED')));
                    $carrier = trim((string) ($_POST['sim_carrier'] ?? 'Smart LTE'));
                    $networkType = substr(trim((string) ($_POST['network_type'] ?? '4G LTE')), 0, 30);
                    $simNumber = substr(trim((string) ($_POST['sim_number'] ?? '')), 0, 30);
                    $signal = isset($_POST['signal_strength_dbm']) && is_numeric($_POST['signal_strength_dbm'])
                        ? max(-140, min(0, (int) $_POST['signal_strength_dbm'])) : -72;
                    $allowance = isset($_POST['data_allowance_mb']) && is_numeric($_POST['data_allowance_mb'])
                        ? max(1, min(102400, (int) $_POST['data_allowance_mb'])) : 500;

                    if (!in_array($simStatus, ['ACTIVE', 'NO_SIM', 'SIM_ERROR'], true)) {
                        $errors[] = 'SIM status must be ACTIVE, NO_SIM or SIM_ERROR.';
                    }
                    if (!in_array($networkStatus, ['CONNECTED', 'WEAK', 'OFFLINE'], true)) {
                        $errors[] = 'Network status must be CONNECTED, WEAK or OFFLINE.';
                    }
                    if (!in_array($carrier, ['Smart LTE', 'Globe LTE', 'DITO 4G'], true)) {
                        $errors[] = 'Carrier must be Smart LTE, Globe LTE or DITO 4G.';
                    }
                    if (!$errors) {
                        $pdo->prepare(
                            'UPDATE authorized_devices
                             SET sim_status = ?, sim_number = ?, sim_carrier = ?, network_type = ?,
                                 network_status = ?, signal_strength_dbm = ?, data_allowance_mb = ?
                             WHERE id = ?'
                        )->execute([
                            $simStatus,
                            $simNumber !== '' ? $simNumber : null,
                            $carrier,
                            $networkType !== '' ? $networkType : '4G LTE',
                            $networkStatus,
                            $signal,
                            $allowance,
                            $id,
                        ]);
                        audit_log('device_sim_updated', $device['device_code'] . ' · ' . $simStatus . ' · ' . $carrier . ' · ' . $networkStatus);
                        flash_set('success', 'SIM and cellular configuration saved for ' . $device['device_code'] . '.');
                        redirect('./devices.php#sim-config');
                    }
                }
            } elseif ($action === 'rotate') {
                $id = (int) ($_POST['device_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT device_code FROM authorized_devices WHERE id = ? LIMIT 1');
                $stmt->execute([$id]);
                $device = $stmt->fetch();
                if (!$device) {
                    $errors[] = 'Device not found.';
                } else {
                    $token = 'agapay_' . bin2hex(random_bytes(20));
                    $pdo->prepare('UPDATE authorized_devices SET api_token_hash = ?, demo_plain_token = ? WHERE id = ?')
                        ->execute([hash('sha256', $token), $token, $id]);
                    audit_log('device_token_rotated', 'Rotated API token for ' . $device['device_code']);
                    flash_set('success', 'New token for ' . $device['device_code'] . ' (shown once, hashed at rest): ' . $token);
                    redirect('./devices.php');
                }
            }
        } catch (Throwable $e) {
            $errors[] = 'The device action could not be completed.';
        }
    }
}

$devices = $pdo->query(
    'SELECT d.*, COUNT(r.id) AS report_count, MAX(r.server_received_at) AS last_report
     FROM authorized_devices d
     LEFT JOIN incident_reports r ON r.device_id = d.id
     GROUP BY d.id
     ORDER BY d.device_code'
)->fetchAll();

$pageTitle    = 'Carabiner Units';
$pageSubtitle = 'Registered AGAPAY hardware, token rotation, and activity monitoring.';
$activeNav    = 'devices';

require __DIR__ . '/includes/header.php';
?>

<?php foreach ($errors as $error): ?>
  <div class="alert alert-danger"><?= e($error) ?></div>
<?php endforeach; ?>

<div class="split-grid">
  <section class="card">
    <div class="card-head">
      <div>
        <h2>Registered Carabiner Units</h2>
        <p class="card-sub"><?= count($devices) ?> unit(s) · SHA-256 token verification on every transmission</p>
      </div>
    </div>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr><th>Device</th><th>Status</th><th>SIM / Network</th><th>Reports</th><th>Last Activity</th><th>Token</th><th>Actions</th></tr>
        </thead>
        <tbody>
          <?php if (!$devices): ?>
            <tr><td colspan="7" class="table-empty">No units registered. Run database/install.php for the demo units.</td></tr>
          <?php endif; ?>
          <?php foreach ($devices as $device): ?>
            <tr>
              <td>
                <span class="report-id"><?= e($device['device_code']) ?></span>
                <span class="text-xs muted" style="display:block"><?= e($device['device_label']) ?></span>
                <span class="text-xs mono" style="color:var(--muted-2)"><?= e($device['firmware_version']) ?></span>
              </td>
              <td>
                <?= (int) $device['is_active'] === 1
                  ? '<span class="badge badge-ok">ACTIVE</span>'
                  : '<span class="badge badge-warn">INACTIVE</span>' ?>
              </td>
              <td>
                <span class="badge <?= $device['sim_status'] === 'ACTIVE' ? 'badge-ok' : 'badge-warn' ?>"><?= e(agapay_sim_label((string) $device['sim_status'])) ?></span>
                <span class="text-xs muted" style="display:block;margin-top:3px"><?= e($device['sim_carrier']) ?> · <?= e($device['network_type']) ?></span>
                <span class="text-xs mono" style="display:block;color:var(--muted-2)"><?= e(agapay_network_label((string) $device['network_status'])) ?> · <?= (int) $device['signal_strength_dbm'] ?> dBm</span>
              </td>
              <td class="mono"><?= number_format((int) $device['report_count']) ?></td>
              <td class="mono text-sm">
                <?= e(fmt_dt($device['last_seen_at'], 'M j, g:i A')) ?><br>
                <span class="text-xs muted">TX: <?= e(fmt_dt($device['last_report'], 'M j, g:i A')) ?></span>
              </td>
              <td>
                <span class="badge badge-neutral mono">SHA-256</span>
                <?php if (!empty($device['demo_plain_token'])): ?>
                  <span class="text-xs muted" style="display:block;margin-top:3px">virtual demo linked</span>
                <?php else: ?>
                  <span class="text-xs" style="display:block;margin-top:3px;color:#FCD34D">no demo token</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="row-gap" style="gap:6px">
                  <form method="post" action="./devices.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit" <?= (int) $device['is_active'] === 1 ? '' : '' ?>>
                      <?= (int) $device['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                  <form method="post" action="./devices.php" onsubmit="return confirm('Rotate the API token for <?= e($device['device_code']) ?>? The previous token stops working immediately.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="rotate">
                    <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit">Rotate token</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Register AGAPAY Unit</h2>
    </div>
    <div class="card-body">
      <form method="post" action="./devices.php" class="form-grid" style="grid-template-columns:1fr">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="register">
        <label class="field">
          <span class="field-label">Device code</span>
          <input type="text" name="device_code" required pattern="[A-Za-z0-9\-]{3,40}" placeholder="AGAPAY-03">
        </label>
        <label class="field">
          <span class="field-label">Unit label</span>
          <input type="text" name="device_label" required maxlength="120" placeholder="AGAPAY Carabiner Unit 03 — Field Charlie">
        </label>
        <button class="btn btn-primary btn-block" type="submit">Register unit</button>
      </form>
      <p class="text-xs muted mt-16">
        An API token is generated automatically and displayed once. Only its SHA-256 hash is used for request
        authentication; the virtual device page uses the linked demo token for simulation.
      </p>
    </div>
  </section>
</div>

<section class="card" id="sim-config" style="margin-top:16px">
  <div class="card-head">
    <div>
      <h2>SIM &amp; Cellular Configuration</h2>
      <p class="card-sub">SIMCom A7670SA LTE settings per unit. Data usage is incremented automatically with every confirmed report transmission.</p>
    </div>
    <span class="badge badge-accent">ADMIN ONLY</span>
  </div>
  <div class="card-body">
    <?php if (!$devices): ?>
      <p class="text-sm muted">No units registered yet.</p>
    <?php endif; ?>
    <div class="sim-config-grid">
      <?php foreach ($devices as $device): ?>
        <?php
        $usedBytes = (int) $device['data_usage_bytes'];
        $allowance = max(1, (int) $device['data_allowance_mb']);
        $usedPct = min(100, (int) round(($usedBytes / 1048576) / $allowance * 100));
        ?>
        <form method="post" action="./devices.php" class="sim-form">
          <?= csrf_field() ?>
          <input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>">
          <header class="sim-form-head">
            <strong class="mono"><?= e($device['device_code']) ?></strong>
            <span class="badge <?= $device['sim_status'] === 'ACTIVE' ? 'badge-ok' : 'badge-warn' ?>"><?= e(agapay_sim_label((string) $device['sim_status'])) ?></span>
          </header>

          <label class="field">
            <span class="field-label">SIM card status</span>
            <select name="sim_status">
              <option value="ACTIVE" <?= $device['sim_status'] === 'ACTIVE' ? 'selected' : '' ?>>SIM Active</option>
              <option value="NO_SIM" <?= $device['sim_status'] === 'NO_SIM' ? 'selected' : '' ?>>No SIM</option>
              <option value="SIM_ERROR" <?= $device['sim_status'] === 'SIM_ERROR' ? 'selected' : '' ?>>SIM Error</option>
            </select>
          </label>

          <label class="field">
            <span class="field-label">SIM number / label</span>
            <input type="text" name="sim_number" maxlength="30" value="<?= e((string) ($device['sim_number'] ?? '')) ?>" placeholder="0917-XXX-1024">
          </label>

          <label class="field">
            <span class="field-label">Carrier</span>
            <select name="sim_carrier">
              <?php foreach (['Smart LTE', 'Globe LTE', 'DITO 4G'] as $carrier): ?>
                <option <?= $device['sim_carrier'] === $carrier ? 'selected' : '' ?>><?= e($carrier) ?></option>
              <?php endforeach; ?>
            </select>
          </label>

          <label class="field">
            <span class="field-label">Network type</span>
            <select name="network_type">
              <?php foreach (['4G LTE', 'LTE Cat-4', '3G WCDMA', '2G GSM'] as $type): ?>
                <option <?= $device['network_type'] === $type ? 'selected' : '' ?>><?= e($type) ?></option>
              <?php endforeach; ?>
            </select>
          </label>

          <label class="field">
            <span class="field-label">Network status</span>
            <select name="network_status">
              <?php foreach (['CONNECTED' => 'Connected', 'WEAK' => 'Weak signal', 'OFFLINE' => 'Offline'] as $value => $label): ?>
                <option value="<?= e($value) ?>" <?= $device['network_status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>

          <label class="field">
            <span class="field-label">Signal strength (dBm)</span>
            <input type="number" name="signal_strength_dbm" min="-140" max="0" step="1" value="<?= (int) $device['signal_strength_dbm'] ?>">
          </label>

          <label class="field">
            <span class="field-label">Data allowance (MB)</span>
            <input type="number" name="data_allowance_mb" min="1" max="102400" step="1" value="<?= $allowance ?>">
          </label>

          <div class="sim-usage">
            <div class="sim-usage-head">
              <span>Mobile data used</span>
              <span class="mono"><?= e(agapay_format_bytes($usedBytes)) ?> / <?= $allowance ?> MB</span>
            </div>
            <div class="data-track"><div class="data-fill<?= $usedPct >= 90 ? ' is-critical' : ($usedPct >= 70 ? ' is-warn' : '') ?>" style="width:<?= $usedPct ?>%"></div></div>
            <span class="text-xs muted"><?= $usedPct ?>% of the configured allowance</span>
          </div>

          <div class="row-gap" style="gap:6px">
            <button class="btn btn-primary btn-sm" type="submit" name="action" value="sim">Save SIM settings</button>
            <button class="btn btn-ghost btn-sm" type="submit" name="action" value="reset_usage" formnovalidate
                    onclick="return confirm('Reset the mobile data usage counter for <?= e($device['device_code']) ?>?');">Reset usage</button>
          </div>
        </form>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
