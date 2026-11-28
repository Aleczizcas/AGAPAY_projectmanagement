<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

if ($AGAPAY_USER['role'] !== 'admin') {
    http_response_code(403);
    require __DIR__ . '/includes/forbidden.php';
    exit;
}

$devices = [];
try {
    $stmt = db()->query(
        'SELECT device_code, device_label, demo_plain_token, is_active, last_seen_at,
                sim_status, sim_number, sim_carrier, network_type, network_status,
                signal_strength_dbm, data_usage_bytes, data_allowance_mb
         FROM authorized_devices ORDER BY device_code'
    );
    $devices = $stmt->fetchAll();
} catch (Throwable $e) {
    $devices = [];
}

$deviceConfig = [];
foreach ($devices as $device) {
    $deviceConfig[] = [
        'code'  => $device['device_code'],
        'label' => $device['device_label'],
        'token' => $device['demo_plain_token'],
        'active' => (int) $device['is_active'] === 1,
        'last_seen_at' => $device['last_seen_at'],
        'sim_status' => $device['sim_status'],
        'sim_number' => $device['sim_number'],
        'sim_carrier' => $device['sim_carrier'],
        'network_type' => $device['network_type'],
        'network_status' => $device['network_status'],
        'signal_strength_dbm' => (int) $device['signal_strength_dbm'],
        'data_usage_bytes' => (int) $device['data_usage_bytes'],
        'data_allowance_mb' => (int) $device['data_allowance_mb'],
    ];
}

$pageTitle     = 'Virtual AGAPAY Carabiner Device';
$pageSubtitle  = 'Interactive hardware simulation for live thesis demonstrations. Reports transmitted here hit the real API and MySQL database.';
$activeNav     = 'device';
$useToastStack = true;
$pageScripts   = ['./assets/js/device.js'];
$pageActions   = '<span class="badge badge-warn">SIMULATION · ADMIN ONLY</span>'
    . '<a class="btn btn-ghost btn-sm" href="./dashboard.php" target="_blank" rel="noopener">Open Dashboard in New Tab ↗</a>';

require __DIR__ . '/includes/header.php';
?>
<script>
  window.AGAPAY_DEVICE_CONFIG = <?= json_encode($deviceConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
  window.AGAPAY_CSRF = <?= json_encode(csrf_token()) ?>;
</script>

<div class="demo-note" role="note">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 2.6 17a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg>
  <div>
    <strong>Live demonstration mode.</strong> This panel behaves like the physical AGAPAY carabiner (ESP32-S3 + NEO-M8N GNSS + SIMCom A7670SA + DS3231 RTC + MicroSD).
    Every transmission is a real <code>POST ./api/submit_report.php</code> with the selected unit's device token. Open
    <a href="./dashboard.php" target="_blank" rel="noopener">dashboard.php</a> in a second window to watch reports arrive live.
    Documented exclusions apply: no SMS fallback, no offline queueing, no continuous tracking, no automated dispatch.
  </div>
</div>

<div class="device-layout">
  <!-- ============================= HARDWARE ============================= -->
  <section class="card hw-stage" aria-label="Simulated AGAPAY carabiner hardware">
    <div class="carabiner" aria-hidden="true">
      <span class="gate"></span>
      <span class="bolt"></span>
    </div>

    <div class="hw-casing">
      <span class="hw-screw tl" aria-hidden="true"></span>
      <span class="hw-screw tr" aria-hidden="true"></span>
      <span class="hw-screw bl" aria-hidden="true"></span>
      <span class="hw-screw br" aria-hidden="true"></span>

      <div class="hw-topline">
        <div class="hw-brand"><strong>AGAPAY</strong> v1.0</div>
        <div class="hw-model">ESP32-S3 · NEO-M8N<br>SIMCom A7670SA · DS3231</div>
      </div>

      <div class="led-bar" aria-label="Status LEDs">
        <div class="led on-green" id="ledPwr"><span class="led-lamp"></span><span class="led-label">PWR</span></div>
        <div class="led on-green" id="ledGnss"><span class="led-lamp"></span><span class="led-label">GNSS</span></div>
        <div class="led on-cyan" id="ledLte"><span class="led-lamp"></span><span class="led-label">LTE</span></div>
        <div class="led" id="ledAck"><span class="led-lamp"></span><span class="led-label">TX/ACK</span></div>
      </div>

      <div class="lcd-bezel">
        <div class="lcd" id="lcd">
          <div class="lcd-topbar">
            <span id="lcdDevice">AGAPAY-01</span>
            <span class="lcd-gps" id="lcdGps">GNSS · FIX</span>
            <span class="lcd-clock" id="lcdClock">--:--:--</span>
          </div>

          <div class="lcd-scene" id="lcdScene">
            <video id="cameraPreview" autoplay muted playsinline hidden></video>
            <img id="sampleFrame" class="lcd-frame" alt="Sample incident preview" hidden>
            <canvas id="captureCanvas" width="640" height="480" aria-hidden="true"></canvas>

            <div class="lcd-overlay">
              <div class="lcd-cat-banner" id="lcdBanner" hidden>
                <span id="lcdBannerText">POLICE ASSISTANCE</span>
                <small id="lcdBannerMeta">CATEGORY LOCKED</small>
              </div>
              <div class="lcd-reticle" id="lcdReticle" hidden><div class="reticle-box"></div></div>
              <div class="lcd-address" id="lcdAddress" hidden></div>
            </div>

            <div class="lcd-badge" id="lcdRec" hidden><span class="rec-dot"></span>REC</div>

            <div class="lcd-idle" id="lcdIdle">
              <div class="tft-logo">AGAPAY</div>
              <p>SELECT ASSISTANCE CATEGORY<br>Camera wakes automatically</p>
              <div class="lcd-cats">
                <span class="c-police">POLICE</span>
                <span class="c-medical">MEDICAL</span>
                <span class="c-fire">FIRE</span>
              </div>
            </div>

            <div class="lcd-alert" id="lcdAlert" hidden></div>
            <div class="lcd-flash" id="lcdFlash"></div>
          </div>

          <div class="lcd-bottom">
            <span id="lcdBuffer">TEMP SD: 0 photo(s)</span>
            <span id="lcdPower">BAT 87% · 4G</span>
          </div>
        </div>
      </div>

      <div class="lcd-mode" role="group" aria-label="Camera source">
        <button type="button" data-mode="camera" class="is-on" id="modeCameraBtn">LAPTOP WEBCAM</button>
        <button type="button" data-mode="sample" id="modeSampleBtn">SAMPLE / UPLOAD</button>
      </div>

      <div class="hw-buttons">
        <div class="hw-cat-row" role="group" aria-label="Assistance category">
          <button type="button" class="hw-btn cat-police" data-category="Police Assistance">POLICE</button>
          <button type="button" class="hw-btn cat-medical" data-category="Medical Assistance">MEDICAL</button>
          <button type="button" class="hw-btn cat-fire" data-category="Fire Assistance">FIRE</button>
        </div>

        <button type="button" class="hw-btn cam" id="cameraBtn" aria-describedby="holdHint">
          <span class="btn-progress" aria-hidden="true"></span>
          CAMERA
          <small>short press: capture · hold 1.2s: transmit</small>
        </button>

        <button type="button" class="hw-btn sos" id="sosBtn">
          ONE-TOUCH SOS
          <small>TRANSMIT NOW · PHOTOS RETAINED</small>
        </button>

        <div class="row-gap" style="justify-content:space-between">
          <button type="button" class="hw-btn reset" id="newReportBtn">NEW / RESET REPORT</button>
          <button type="button" class="btn btn-ghost btn-sm" id="submitAssist" title="Accessible alternative to holding the hardware button">
            Hold 1.2s to Submit
          </button>
        </div>
        <p class="hw-hint" id="holdHint">Hold CAMERA for 1.2 seconds to finalize and transmit. Transmission is only confirmed when the server returns can_delete_temp_sd.</p>
      </div>

      <div class="sd-tray" aria-live="polite">
        <div class="sd-tray-head">
          <span>TEMP MICROSD BUFFER</span>
          <strong id="sdCount">0 photos</strong>
        </div>
        <div class="sd-thumbs" id="sdThumbs"><div class="sd-empty">No buffered photos</div></div>
        <div class="sd-tray-head" style="margin-top:7px">
          <span id="sdStatus">Awaiting capture…</span>
          <span id="sdAckBadge" class="sync-badge"></span>
        </div>
      </div>
    </div>
  </section>

  <!-- ============================= CONSOLE ============================= -->
  <section class="console-stack" aria-label="Demonstration controls and telemetry">
    <article class="card">
      <div class="card-head">
        <div>
          <h2>Demo Environment Controls</h2>
          <p class="card-sub">Simulate GNSS, RTC, and LTE conditions to demonstrate the thesis limitations faithfully.</p>
        </div>
        <span class="badge badge-accent mono" id="demoEnvBadge">SCENARIO</span>
      </div>
      <div class="card-body">
        <div class="control-section">
          <p class="control-title"><span class="idx">01</span> Registered Carabiner Unit</p>
          <label class="field">
            <select id="deviceSelect" aria-label="Registered device">
              <?php if (!$deviceConfig): ?>
                <option value="">No registered devices — run database/install.php</option>
              <?php endif; ?>
              <?php foreach ($deviceConfig as $device): ?>
                <option value="<?= e($device['code']) ?>" <?= $device['active'] ? '' : 'disabled' ?>>
                  <?= e($device['code']) ?> — <?= e($device['label']) ?><?= $device['active'] ? '' : ' (inactive)' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
          <p class="seg-help">Device token is verified as SHA-256 against <code>authorized_devices</code> on every transmission.</p>
        </div>

        <div class="control-section">
          <p class="control-title"><span class="idx">02</span> GPS / GNSS Signal (NEO-M8N)</p>
          <div class="seg seg-ok" role="radiogroup" aria-label="GPS signal state">
            <label><input type="radio" name="gpsState" value="valid" checked><span>Valid Satellite Fix</span></label>
            <label><input type="radio" name="gpsState" value="none"><span>Signal Unavailable</span></label>
          </div>
          <div class="preset-grid" id="presetGrid">
            <button type="button" class="preset-btn is-on" data-lat="14.3396" data-lng="121.0806" data-label="Biñan City Hall" data-address="Biñan City Hall, Brgy. Zapote, Biñan City, Laguna" data-acc="3.4" data-sats="11">
              <strong>Biñan City Hall</strong><span class="mono">Brgy. Zapote · 14.3396, 121.0806</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3364" data-lng="121.0842" data-label="PUP Biñan Campus" data-address="PUP Biñan Campus, Brgy. Zapote, Biñan City, Laguna" data-acc="4.2" data-sats="9">
              <strong>PUP Biñan Campus</strong><span class="mono">Brgy. Zapote · 14.3364, 121.0842</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3352" data-lng="121.0806" data-label="Biñan Public Market" data-address="Biñan Public Market, Brgy. Poblacion, Biñan City, Laguna" data-acc="4.6" data-sats="10">
              <strong>Biñan Public Market</strong><span class="mono">Brgy. Poblacion · 14.3352, 121.0806</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3267" data-lng="121.0762" data-label="Pavilion Mall Biñan" data-address="Pavilion Mall Biñan, Brgy. San Antonio, Biñan City, Laguna" data-acc="4.8" data-sats="10">
              <strong>Pavilion Mall Biñan</strong><span class="mono">Brgy. San Antonio · 14.3267, 121.0762</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3335" data-lng="121.0812" data-label="Alonte Sports Arena" data-address="Alonte Sports Arena, Brgy. Zapote, Biñan City, Laguna" data-acc="3.9" data-sats="12">
              <strong>Alonte Sports Arena</strong><span class="mono">Brgy. Zapote · 14.3335, 121.0812</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3437" data-lng="121.0735" data-label="Brgy. Canlalay Highway" data-address="National Highway, Brgy. Canlalay, Biñan City, Laguna" data-acc="5.4" data-sats="8">
              <strong>Brgy. Canlalay Highway</strong><span class="mono">Brgy. Canlalay · 14.3437, 121.0735</span>
            </button>
            <button type="button" class="preset-btn" data-lat="14.3210" data-lng="121.0555" data-label="Brgy. San Francisco / Southwoods" data-address="Southwoods, Brgy. San Francisco, Biñan City, Laguna" data-acc="6.1" data-sats="7">
              <strong>Brgy. San Francisco</strong><span class="mono">Southwoods · 14.3210, 121.0555</span>
            </button>
          </div>
          <label class="field" style="margin-top:8px">
            <span class="field-label">Custom specific location (typed by the operator)</span>
            <input type="text" id="customAddress" maxlength="120" autocomplete="off"
                   placeholder="e.g. 24 Sampaguita St., Brgy. Sto. Domingo, Biñan City, Laguna">
          </label>
          <p class="seg-help" id="gpsHelp">Fix available — reports carry coordinates and plot on the dashboard map.</p>
          <p class="seg-help" id="addressHelp"><strong>Transmitted address:</strong> —</p>
        </div>

        <div class="control-section">
          <p class="control-title"><span class="idx">03</span> Timestamp Source</p>
          <div class="seg" role="radiogroup" aria-label="Time source">
            <label><input type="radio" name="timeSource" value="GNSS" checked><span>NEO-M8N GNSS (Primary)</span></label>
            <label><input type="radio" name="timeSource" value="RTC"><span>DS3231 RTC (Backup)</span></label>
          </div>
        </div>

        <div class="control-section">
          <p class="control-title"><span class="idx">04</span> SIM Card · Cellular Network · Data</p>
          <div class="seg seg-ok" role="radiogroup" aria-label="SIM card state">
            <label><input type="radio" name="simState" value="ACTIVE" checked><span>Active SIM Inserted</span></label>
            <label><input type="radio" name="simState" value="NO_SIM"><span>No SIM Card</span></label>
          </div>
          <label class="field" style="margin-top:8px">
            <span class="field-label">SIM carrier</span>
            <select id="simCarrier">
              <option value="Smart LTE">Smart LTE</option>
              <option value="Globe LTE">Globe LTE</option>
              <option value="DITO 4G">DITO 4G</option>
            </select>
          </label>
          <div class="seg" role="radiogroup" aria-label="Network condition" style="margin-top:8px">
            <label><input type="radio" name="networkState" value="STRONG" checked><span>4G LTE · −68 dBm</span></label>
            <label><input type="radio" name="networkState" value="WEAK"><span>Weak · −105 dBm</span></label>
            <label><input type="radio" name="networkState" value="OFFLINE"><span>Offline</span></label>
          </div>
          <p class="seg-help" id="lteHelp">Uplink ready. Reports transmit immediately over the active SIM.</p>
          <div class="sim-usage" style="margin-top:10px">
            <div class="sim-usage-head">
              <span>Mobile data used</span>
              <span class="mono" id="demoDataUsage">— / 500 MB</span>
            </div>
            <div class="data-track"><div class="data-fill" id="demoDataFill" style="width:0%"></div></div>
            <span class="text-xs muted" id="demoDataNote">Increments after every confirmed transmission.</span>
          </div>
        </div>
      </div>
    </article>

    <article class="card">
      <div class="card-head">
        <h2>Live Device Telemetry</h2>
        <span class="badge badge-neutral mono" id="telemetryState">STANDBY</span>
      </div>
      <div class="card-body">
        <div class="telemetry">
          <div class="tele-cell"><div class="detail-label">Device</div><div class="detail-value" id="teleDevice">AGAPAY-01</div></div>
          <div class="tele-cell"><div class="detail-label">GNSS</div><div class="detail-value" id="teleGps">FIX · 14.339600, 121.080600</div></div>
          <div class="tele-cell"><div class="detail-label">Time Source</div><div class="detail-value" id="teleTime">GNSS</div></div>
          <div class="tele-cell"><div class="detail-label">Cellular</div><div class="detail-value" id="teleLte">4G LTE · ONLINE</div></div>
          <div class="tele-cell"><div class="detail-label">SIM / Mobile Data</div><div class="detail-value" id="teleSim">SIM Active · 0 KB / 500 MB</div></div>
          <div class="tele-cell"><div class="detail-label">MicroSD Buffer</div><div class="detail-value" id="teleBuffer">0 photo(s)</div></div>
          <div class="tele-cell"><div class="detail-label">Last Acknowledgment</div><div class="detail-value" id="teleAck">—</div></div>
        </div>
      </div>
    </article>

    <article class="card">
      <div class="card-head">
        <div>
          <h2>Live JSON API Console</h2>
          <p class="card-sub">Exact HTTP status, round-trip latency, and server acknowledgment payload.</p>
        </div>
        <button class="btn btn-ghost btn-sm" type="button" id="clearConsole">Clear</button>
      </div>
      <div class="card-body flush">
        <div class="api-console" id="apiConsole">
          <div class="api-empty">Waiting for the first transmission from the virtual device…</div>
        </div>
      </div>
    </article>
  </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
