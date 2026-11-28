<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

$pdo = db();

$total      = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn();
$today      = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE DATE(server_received_at) = CURDATE()')->fetchColumn();
$last7      = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE server_received_at >= (NOW() - INTERVAL 7 DAY)')->fetchColumn();
$photos     = (int) $pdo->query('SELECT COALESCE(SUM(photo_count), 0) FROM incident_reports')->fetchColumn();
$reviewed   = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE status = 'REVIEWED'")->fetchColumn();
$avgProc    = (int) round((float) $pdo->query('SELECT COALESCE(AVG(processing_ms), 0) FROM incident_reports')->fetchColumn());
$avgLatency = (int) round((float) $pdo->query('SELECT COALESCE(AVG(TIMESTAMPDIFF(MICROSECOND, device_created_at, server_received_at) / 1000), 0) FROM incident_reports')->fetchColumn());
$maxProc    = (int) $pdo->query('SELECT COALESCE(MAX(processing_ms), 0) FROM incident_reports')->fetchColumn();

$categoryRows = $pdo->query('SELECT category, COUNT(*) AS total FROM incident_reports GROUP BY category')->fetchAll();
$byCategory = array_fill_keys(AGAPAY_CATEGORIES, 0);
foreach ($categoryRows as $row) {
    if (isset($byCategory[$row['category']])) {
        $byCategory[$row['category']] = (int) $row['total'];
    }
}

$methodRows = $pdo->query('SELECT reporting_method, COUNT(*) AS total FROM incident_reports GROUP BY reporting_method')->fetchAll();
$byMethod = ['CAMERA' => 0, 'ONE_TOUCH_SOS' => 0];
foreach ($methodRows as $row) {
    $byMethod[$row['reporting_method']] = (int) $row['total'];
}
$cameraPct = $total > 0 ? round($byMethod['CAMERA'] / $total * 100) : 0;
$sosPct = $total > 0 ? 100 - $cameraPct : 0;

$gpsValid = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE gps_available = 1')->fetchColumn();
$gpsMissing = (int) $pdo->query('SELECT COUNT(*) FROM incident_reports WHERE gps_available = 0')->fetchColumn();
$gpsPct = $total > 0 ? round($gpsValid / $total * 100) : 0;

$gnssCount = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE time_source = 'GNSS'")->fetchColumn();
$rtcCount = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE time_source = 'RTC'")->fetchColumn();
$gnssPct = $total > 0 ? round($gnssCount / $total * 100) : 0;

$deviceRows = $pdo->query(
    'SELECT d.device_code, d.device_label, d.is_active, d.last_seen_at,
            COUNT(r.id) AS reports, COALESCE(SUM(r.photo_count), 0) AS photos,
            MAX(r.server_received_at) AS last_report
     FROM authorized_devices d
     LEFT JOIN incident_reports r ON r.device_id = d.id
     GROUP BY d.id, d.device_code, d.device_label, d.is_active, d.last_seen_at
     ORDER BY reports DESC, d.device_code'
)->fetchAll();

$reviewRows = $pdo->query(
    "SELECT DATE(server_received_at) AS day, COUNT(*) AS total FROM incident_reports
     WHERE server_received_at >= (NOW() - INTERVAL 7 DAY)
     GROUP BY DATE(server_received_at) ORDER BY day"
)->fetchAll();
$daily = [];
foreach ($reviewRows as $row) {
    $daily[$row['day']] = (int) $row['total'];
}

$pageTitle    = 'Evaluation Analytics';
$pageSubtitle = 'Thesis evaluation metrics computed directly from confirmed AGAPAY transmissions.';
$activeNav    = 'analytics';
$pageActions  = '<a class="btn btn-primary btn-sm" href="./api/export_csv.php">Export CSV</a>'
    . '<button class="btn btn-ghost btn-sm" type="button" onclick="window.print()">Print Monitoring Report</button>';

require __DIR__ . '/includes/header.php';

function pct_width(int $value, int $total): int
{
    return $total > 0 ? (int) round($value / $total * 100) : 0;
}
?>

<section class="stat-strip" aria-label="Evaluation summary">
  <div class="stat-box">
    <p class="kpi-label">Confirmed Reports</p>
    <div class="stat-value"><?= number_format($total) ?></div>
    <p class="stat-note"><?= number_format($today) ?> today · <?= number_format($last7) ?> in 7 days</p>
  </div>
  <div class="stat-box">
    <p class="kpi-label">Photo Evidence</p>
    <div class="stat-value"><?= number_format($photos) ?></div>
    <p class="stat-note">Stored via secure view_photo.php</p>
  </div>
  <div class="stat-box">
    <p class="kpi-label">Manual Reviews</p>
    <div class="stat-value"><?= number_format($reviewed) ?></div>
    <p class="stat-note">Human monitoring only · no auto-dispatch</p>
  </div>
  <div class="stat-box">
    <p class="kpi-label">Avg Server Processing</p>
    <div class="stat-value"><?= number_format($avgProc) ?> <span style="font-size:12px;color:var(--muted)">ms</span></div>
    <p class="stat-note">Peak <?= number_format($maxProc) ?> ms</p>
  </div>
  <div class="stat-box">
    <p class="kpi-label">Avg Delivery Latency</p>
    <div class="stat-value"><?= number_format($avgLatency) ?> <span style="font-size:12px;color:var(--muted)">ms</span></div>
    <p class="stat-note">Device timestamp → server receipt</p>
  </div>
</section>

<section class="chart-grid">
  <article class="card">
    <div class="card-head">
      <div>
        <h2>Reports by Assistance Category</h2>
        <p class="card-sub">Fixed three-category taxonomy</p>
      </div>
      <span class="badge badge-neutral mono"><?= number_format($total) ?> total</span>
    </div>
    <div class="card-body">
      <div class="bar-chart">
        <?php foreach ($byCategory as $category => $count): $pct = pct_width($count, $total); ?>
          <div class="bar-row">
            <span><?= e($category) ?></span>
            <div class="bar-track">
              <div class="bar-fill" style="width:<?= $pct ?>%;background:<?= e(AGAPAY_CATEGORY_COLORS[$category]) ?>"></div>
            </div>
            <span class="bar-value"><?= number_format($count) ?> <small>(<?= $pct ?>%)</small></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>Reporting Method Ratio</h2>
        <p class="card-sub">Camera capture vs. One-Touch SOS</p>
      </div>
    </div>
    <div class="card-body">
      <div class="ring-wrap">
        <div class="donut" style="background: conic-gradient(#38BDF8 0 <?= $cameraPct ?>%, #F97316 <?= $cameraPct ?>% 100%)">
          <div class="donut-center">
            <div>
              <strong><?= $cameraPct ?>%</strong>
              <span>CAMERA</span>
            </div>
          </div>
        </div>
        <ul class="donut-legend" style="flex:1;min-width:150px;padding:0;margin:0">
          <li><span class="legend-swatch" style="background:#38BDF8"></span> Camera + MicroSD <span class="val"><?= number_format($byMethod['CAMERA']) ?></span></li>
          <li><span class="legend-swatch" style="background:#F97316"></span> One-Touch SOS <span class="val"><?= number_format($byMethod['ONE_TOUCH_SOS']) ?></span></li>
          <li class="muted text-xs" style="display:block;margin-top:6px">SOS share: <?= $sosPct ?>% of confirmed reports</li>
        </ul>
      </div>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>GPS Fix vs. Location Unavailable</h2>
        <p class="card-sub">Reports accepted without a fix are never plotted as 0, 0</p>
      </div>
    </div>
    <div class="card-body">
      <div class="bar-chart">
        <?php $gpsRows = [
            ['Valid GNSS Fix', $gpsValid, '#22C55E'],
            ['Location Unavailable', $gpsMissing, '#F59E0B'],
        ]; foreach ($gpsRows as [$label, $count, $color]): $pct = pct_width($count, $total); ?>
          <div class="bar-row">
            <span><?= e($label) ?></span>
            <div class="bar-track"><div class="bar-fill" style="width:<?= $pct ?>%;background:<?= $color ?>"></div></div>
            <span class="bar-value"><?= number_format($count) ?> <small>(<?= $pct ?>%)</small></span>
          </div>
        <?php endforeach; ?>
      </div>
      <p class="text-xs muted mt-16">Overall fix rate <strong class="mono" style="color:var(--text-strong)"><?= $gpsPct ?>%</strong> — reports without a fix are still transmitted when cellular data is available.</p>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>Timestamp Source</h2>
        <p class="card-sub">NEO-M8N GNSS primary · DS3231 RTC backup</p>
      </div>
    </div>
    <div class="card-body">
      <div class="bar-chart">
        <div class="bar-row">
          <span>GNSS (NEO-M8N)</span>
          <div class="bar-track"><div class="bar-fill" style="width:<?= $gnssPct ?>%;background:#38BDF8"></div></div>
          <span class="bar-value"><?= number_format($gnssCount) ?></span>
        </div>
        <div class="bar-row">
          <span>RTC (DS3231)</span>
          <div class="bar-track"><div class="bar-fill" style="width:<?= pct_width($rtcCount, $total) ?>%;background:#F59E0B"></div></div>
          <span class="bar-value"><?= number_format($rtcCount) ?></span>
        </div>
      </div>
      <p class="text-xs muted mt-16">GNSS supplies the device clock whenever a fix is available; the DS3231 backup labels RTC timestamps explicitly in the dashboard and exports.</p>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>Reports — Last 7 Days</h2>
        <p class="card-sub">Confirmed transmissions per day (PHT)</p>
      </div>
    </div>
    <div class="card-body">
      <div class="bar-chart">
        <?php
        $maxDaily = max(1, $daily ? max($daily) : 1);
        for ($i = 6; $i >= 0; $i--):
            $day = date('Y-m-d', strtotime("-$i day"));
            $count = $daily[$day] ?? 0;
            $pct = (int) round($count / $maxDaily * 100);
        ?>
          <div class="bar-row">
            <span class="mono"><?= e(date('D, M j', strtotime($day))) ?></span>
            <div class="bar-track"><div class="bar-fill" style="width:<?= $pct ?>%;background:linear-gradient(90deg,#38BDF8,#2563EB)"></div></div>
            <span class="bar-value"><?= $count ?></span>
          </div>
        <?php endfor; ?>
      </div>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>Evaluation Notes</h2>
        <p class="card-sub">Scope boundaries recorded for the defense</p>
      </div>
    </div>
    <div class="card-body">
      <ul class="kv-list" style="padding:0;margin:0;list-style:none">
        <li class="kv-row"><dt>Reporting methods</dt><dd>Camera (MicroSD buffer) · One-Touch SOS</dd></li>
        <li class="kv-row"><dt>Categories</dt><dd>Police · Medical · Fire (fixed, locked per report)</dd></li>
        <li class="kv-row"><dt>Delivery guarantee</dt><dd>Confirmed only after atomic report + photo commit</dd></li>
        <li class="kv-row"><dt>Cellular outage</dt><dd>Clean failure · no SMS fallback · no queueing</dd></li>
        <li class="kv-row"><dt>Tracking</dt><dd>Point-in-time fix only; no continuous tracking</dd></li>
        <li class="kv-row"><dt>Decision support</dt><dd>None — human CDRRMO personnel verify and dispatch</dd></li>
      </ul>
    </div>
  </article>
</section>

<section class="card mt-16">
  <div class="card-head">
    <div>
      <h2>Latest Confirmed Reports — Specific Locations</h2>
      <p class="card-sub">Printable incident log with the resolved Biñan City address and exact coordinates</p>
    </div>
    <span class="badge badge-neutral mono">last 10</span>
  </div>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr><th>Report ID</th><th>Category</th><th>Specific Location</th><th>Latitude</th><th>Longitude</th><th>Received</th></tr>
      </thead>
      <tbody>
        <?php
        $latestRows = $pdo->query(
            'SELECT report_code, category, gps_available, latitude, longitude, location_address, server_received_at
             FROM incident_reports ORDER BY server_received_at DESC, id DESC LIMIT 10'
        )->fetchAll();
        ?>
        <?php if (!$latestRows): ?>
          <tr><td colspan="6" class="table-empty">No confirmed reports yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($latestRows as $row): ?>
          <tr>
            <td class="mono"><?= e($row['report_code']) ?></td>
            <td><?= e($row['category']) ?></td>
            <td>
              <?php if ((int) $row['gps_available'] === 1): ?>
                <strong><?= e($row['location_address'] ?: 'Specific address not resolved') ?></strong>
              <?php else: ?>
                <span class="badge badge-warn">Location Unavailable</span>
              <?php endif; ?>
            </td>
            <td class="mono text-sm"><?= $row['latitude'] !== null ? e($row['latitude']) : '—' ?></td>
            <td class="mono text-sm"><?= $row['longitude'] !== null ? e($row['longitude']) : '—' ?></td>
            <td class="mono text-sm"><?= e(fmt_dt($row['server_received_at'], 'M j, g:i A')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="card mt-16">
  <div class="card-head">
    <div>
      <h2>Carabiner Unit Performance</h2>
      <p class="card-sub">Registered AGAPAY units and their confirmed transmissions</p>
    </div>
    <a class="btn btn-ghost btn-sm" href="./api/export_csv.php">Export all reports (CSV)</a>
  </div>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr><th>Device Code</th><th>Unit Label</th><th>Status</th><th>Reports</th><th>Photos</th><th>Last Activity</th><th>Last Transmission</th></tr>
      </thead>
      <tbody>
        <?php if (!$deviceRows): ?>
          <tr><td colspan="7" class="table-empty">No carabiner units registered yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($deviceRows as $device): ?>
          <tr>
            <td class="mono"><?= e($device['device_code']) ?></td>
            <td><?= e($device['device_label']) ?></td>
            <td>
              <?= (int) $device['is_active'] === 1
                ? '<span class="badge badge-ok">ACTIVE</span>'
                : '<span class="badge badge-warn">INACTIVE</span>' ?>
            </td>
            <td class="mono"><?= number_format((int) $device['reports']) ?></td>
            <td class="mono"><?= number_format((int) $device['photos']) ?></td>
            <td class="mono text-sm"><?= e(fmt_dt($device['last_seen_at'], 'M j, Y g:i A')) ?></td>
            <td class="mono text-sm"><?= e(fmt_dt($device['last_report'], 'M j, Y g:i A')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<p class="text-xs muted" style="padding:0 4px">
  Metrics generated <?= e(fmt_dt(now_sql())) ?> · AGAPAY is a supplemental incident reporting tool. Incident verification,
  severity assessment, prioritization, and responder dispatch remain the responsibility of authorized Biñan City CDRRMO personnel.
</p>

<?php require __DIR__ . '/includes/footer.php'; ?>
