/* =====================================================================
   AGAPAY — Virtual Carabiner Device
   Simulates the ESP32-S3 firmware flow against the real ingestion API:
   category lock -> camera wake -> MicroSD buffering -> transmit -> ACK.
   ===================================================================== */
(function () {
  'use strict';

  var A = window.AGAPAY;
  var config = window.AGAPAY_DEVICE_CONFIG || [];
  var csrf = window.AGAPAY_CSRF || '';
  var HOLD_MS = 1200;

  var CATEGORY_COLORS = {
    'Police Assistance': '#3B82F6',
    'Medical Assistance': '#10B981',
    'Fire Assistance': '#EF4444'
  };
  var CATEGORY_LABELS = {
    'Police Assistance': 'POLICE ASSISTANCE',
    'Medical Assistance': 'MEDICAL ASSISTANCE',
    'Fire Assistance': 'FIRE ASSISTANCE'
  };

  var el = function (id) { return document.getElementById(id); };

  var dom = {
    ledPwr: el('ledPwr'),
    ledGnss: el('ledGnss'),
    ledLte: el('ledLte'),
    ledAck: el('ledAck'),
    lcdDevice: el('lcdDevice'),
    lcdGps: el('lcdGps'),
    lcdClock: el('lcdClock'),
    lcdIdle: el('lcdIdle'),
    lcdBanner: el('lcdBanner'),
    lcdBannerText: el('lcdBannerText'),
    lcdBannerMeta: el('lcdBannerMeta'),
    lcdReticle: el('lcdReticle'),
    lcdAddress: el('lcdAddress'),
    lcdRec: el('lcdRec'),
    lcdAlert: el('lcdAlert'),
    lcdFlash: el('lcdFlash'),
    lcdBuffer: el('lcdBuffer'),
    lcdPower: el('lcdPower'),
    video: el('cameraPreview'),
    sampleFrame: el('sampleFrame'),
    canvas: el('captureCanvas'),
    deviceSelect: el('deviceSelect'),
    cameraBtn: el('cameraBtn'),
    sosBtn: el('sosBtn'),
    newBtn: el('newReportBtn'),
    submitAssist: el('submitAssist'),
    sdCount: el('sdCount'),
    sdThumbs: el('sdThumbs'),
    sdStatus: el('sdStatus'),
    sdAckBadge: el('sdAckBadge'),
    apiConsole: el('apiConsole'),
    telemetryState: el('telemetryState'),
    gpsHelp: el('gpsHelp'),
    lteHelp: el('lteHelp'),
    presetGrid: el('presetGrid'),
    demoEnvBadge: el('demoEnvBadge')
  };

  var state = {
    device: null,
    category: null,
    gps: true,
    preset: {
      lat: 14.3396,
      lng: 121.0806,
      label: 'Biñan City Hall',
      address: 'Biñan City Hall, Brgy. Zapote, Biñan City, Laguna',
      acc: 3.4,
      sats: 11
    },
    customAddress: '',
    timeSource: 'GNSS',
    lte: true,
    simStatus: 'ACTIVE',
    simCarrier: 'Smart LTE',
    networkStatus: 'CONNECTED',
    networkType: '4G LTE',
    dataUsage: 0,
    dataAllowance: 500,
    mode: 'camera',
    photos: [],
    stream: null,
    busy: false,
    battery: 84,
    signal: -68,
    lastAck: null
  };

  function formatBytes(bytes) {
    bytes = Number(bytes || 0);
    if (bytes <= 0) { return '0 KB'; }
    if (bytes < 1024) { return bytes + ' B'; }
    if (bytes < 1048576) { return (bytes / 1024).toFixed(1) + ' KB'; }
    return (bytes / 1048576).toFixed(2) + ' MB';
  }

  /** Address actually transmitted: operator-typed value wins, else the preset. */
  function currentAddress() {
    var typed = (state.customAddress || '').trim();
    return typed !== '' ? typed : (state.preset.address || state.preset.label || '');
  }

  function simLabel() {
    if (state.simStatus === 'NO_SIM') { return 'No SIM'; }
    if (state.simStatus === 'SIM_ERROR') { return 'SIM Error'; }
    return 'SIM Active';
  }

  function networkLabel() {
    if (state.networkStatus === 'OFFLINE') { return 'Offline'; }
    if (state.networkStatus === 'WEAK') { return 'Weak Signal'; }
    return state.networkType + ' Connected';
  }

  var sampleCanvases = {};
  var sampleDataUrls = {};
  var clockTimer = null;

  /* ------------------------------------------------------------------
   * Sample incident scene rendering (canvas, no external assets)
   * ---------------------------------------------------------------- */
  function drawSampleScene(category, canvas) {
    var g = canvas.getContext('2d');
    var w = canvas.width;
    var h = canvas.height;
    var palette = {
      'Police Assistance': { top: '#071129', bottom: '#24345C', accent: '#3B82F6', night: true, road: '#10141C' },
      'Medical Assistance': { top: '#96BFE2', bottom: '#E2F0FC', accent: '#10B981', night: false, road: '#3A3E46' },
      'Fire Assistance': { top: '#180908', bottom: '#802C0C', accent: '#EF4444', night: true, road: '#16161C' }
    }[category] || { top: '#141826', bottom: '#46506E', accent: '#38BDF8', night: true, road: '#1A1E28' };

    var sky = g.createLinearGradient(0, 0, 0, h * 0.8);
    sky.addColorStop(0, palette.top);
    sky.addColorStop(1, palette.bottom);
    g.fillStyle = sky;
    g.fillRect(0, 0, w, h);

    // celestial glow
    var glow = g.createRadialGradient(w * 0.82, h * 0.16, 4, w * 0.82, h * 0.16, 160);
    glow.addColorStop(0, palette.night ? 'rgba(226,234,250,.9)' : 'rgba(255,248,214,.95)');
    glow.addColorStop(0.25, palette.accent + '55');
    glow.addColorStop(1, 'rgba(0,0,0,0)');
    g.fillStyle = glow;
    g.fillRect(0, 0, w, h);

    // skyline
    var seed = category.length * 37;
    for (var x = -20, i = 0; x < w + 40; i++) {
      seed = (seed * 1103515245 + 12345) % 2147483647;
      var bw = 40 + (seed % 60);
      var bh = 50 + ((seed >> 3) % 110);
      var base = h * 0.74;
      g.fillStyle = palette.night ? 'rgba(18,22,34,.94)' : 'rgba(128,146,170,.85)';
      g.fillRect(x, base - bh, bw, bh);
      // windows
      g.fillStyle = palette.night ? 'rgba(250,214,137,.55)' : 'rgba(255,255,255,.5)';
      for (var wy = base - bh + 12; wy < base - 12; wy += 20) {
        for (var wx = x + 9; wx < x + bw - 10; wx += 16) {
          seed = (seed * 1103515245 + 12345) % 2147483647;
          if (seed % 5 < 2) { g.fillRect(wx, wy, 6, 8); }
        }
      }
      x += bw + 10 + (seed % 14);
    }

    // road
    var roadTop = h * 0.75;
    g.fillStyle = palette.road;
    g.fillRect(0, roadTop, w, h - roadTop);
    g.fillStyle = 'rgba(255,255,255,.16)';
    g.fillRect(0, roadTop, w, 4);
    g.fillStyle = 'rgba(236,220,96,.55)';
    for (var dx = -40; dx < w; dx += 72) { g.fillRect(dx, roadTop + 64, 38, 6); }

    g.save();
    if (category === 'Police Assistance') {
      // patrol car
      var bodyY = roadTop - 52;
      g.fillStyle = '#111E38';
      roundRect(g, 96, bodyY, 320, 78, 10);
      g.fill();
      g.fillStyle = '#EDF2FA';
      g.fillRect(96, bodyY, 320, 16);
      g.fillStyle = '#1E2E4E';
      roundRect(g, 150, bodyY - 48, 210, 52, 8);
      g.fill();
      g.fillStyle = 'rgba(130,170,220,.55)';
      g.fillRect(164, bodyY - 40, 84, 34);
      g.fillRect(262, bodyY - 40, 84, 34);
      g.fillStyle = '#DC2626';
      g.fillRect(196, bodyY - 74, 54, 22);
      g.fillStyle = '#2563EB';
      g.fillRect(254, bodyY - 74, 54, 22);
      var lg = g.createRadialGradient(223, bodyY - 63, 2, 223, bodyY - 63, 96);
      lg.addColorStop(0, 'rgba(255,90,90,.55)');
      lg.addColorStop(1, 'rgba(255,90,90,0)');
      g.fillStyle = lg; g.fillRect(80, bodyY - 160, 300, 260);
      var bg2 = g.createRadialGradient(281, bodyY - 63, 2, 281, bodyY - 63, 96);
      bg2.addColorStop(0, 'rgba(80,140,255,.5)');
      bg2.addColorStop(1, 'rgba(80,140,255,0)');
      g.fillStyle = bg2; g.fillRect(120, bodyY - 160, 320, 260);
      g.fillStyle = '#3B82F6';
      g.fillRect(112, bodyY + 36, 126, 12);
      g.fillStyle = '#DC2626';
      g.fillRect(262, bodyY + 36, 138, 12);
      wheel(g, 152, bodyY + 78, 30);
      wheel(g, 362, bodyY + 78, 30);
    } else if (category === 'Medical Assistance') {
      var vy = roadTop - 58;
      g.fillStyle = '#F2F6FA';
      roundRect(g, 86, vy, 360, 82, 10);
      g.fill();
      g.fillStyle = '#DC2626';
      g.fillRect(86, vy, 360, 10);
      g.fillStyle = '#E7EEF5';
      roundRect(g, 148, vy - 50, 200, 54, 8);
      g.fill();
      g.fillStyle = 'rgba(96,140,180,.6)';
      g.fillRect(162, vy - 42, 80, 34);
      g.fillRect(256, vy - 42, 78, 34);
      g.fillStyle = '#10B981';
      g.fillRect(244, vy + 18, 40, 46);
      g.fillRect(228, vy + 32, 72, 20);
      g.fillStyle = '#DC2626';
      g.fillRect(94, vy + 72, 344, 8);
      wheel(g, 146, vy + 82, 28);
      wheel(g, 386, vy + 82, 28);
    } else if (category === 'Fire Assistance') {
      // burning building
      g.fillStyle = '#1E1714';
      g.fillRect(64, roadTop - 190, 190, 196);
      for (var wy2 = roadTop - 176; wy2 < roadTop - 20; wy2 += 32) {
        for (var wx2 = 80; wx2 < 238; wx2 += 36) {
          var lit = ((wx2 + wy2) % 7) < 2;
          g.fillStyle = lit ? 'rgba(255,186,92,.85)' : '#120F0E';
          g.fillRect(wx2, wy2, 18, 18);
        }
      }
      for (var f = 0; f < 10; f++) {
        var fx = 300 + f * 28;
        var fh = 74 + Math.sin(f * 0.9) * 46;
        var fg = g.createLinearGradient(0, roadTop, 0, roadTop - fh);
        fg.addColorStop(0, '#D93014');
        fg.addColorStop(0.45, '#F7941E');
        fg.addColorStop(1, '#FCE878');
        g.fillStyle = fg;
        g.beginPath();
        g.moveTo(fx - 15, roadTop);
        g.quadraticCurveTo(fx - 10, roadTop - fh * 0.6, fx + 2, roadTop - fh);
        g.quadraticCurveTo(fx + 12, roadTop - fh * 0.55, fx + 15, roadTop);
        g.closePath();
        g.fill();
      }
      var fglow = g.createRadialGradient(430, roadTop - 30, 10, 430, roadTop - 30, 260);
      fglow.addColorStop(0, 'rgba(255,130,40,.4)');
      fglow.addColorStop(1, 'rgba(255,130,40,0)');
      g.fillStyle = fglow; g.fillRect(150, 0, 490, h);
      g.fillStyle = 'rgba(120,120,132,.12)';
      for (var s = 0; s < 6; s++) {
        g.beginPath();
        g.arc(180 + s * 40, 50 + Math.sin(s * 1.7) * 28, 38, 0, Math.PI * 2);
        g.fill();
      }
    }
    g.restore();

    // vignette
    var vig = g.createRadialGradient(w / 2, h / 2, h * 0.32, w / 2, h / 2, h * 0.92);
    vig.addColorStop(0, 'rgba(0,0,0,0)');
    vig.addColorStop(1, 'rgba(0,0,0,.55)');
    g.fillStyle = vig;
    g.fillRect(0, 0, w, h);

    // HUD
    g.fillStyle = 'rgba(56,189,248,.9)';
    g.font = '600 15px "JetBrains Mono", Consolas, monospace';
    g.fillText('AGAPAY SAMPLE FRAME', 20, 32);
    g.fillStyle = 'rgba(226,232,240,.75)';
    g.font = '500 12px "JetBrains Mono", Consolas, monospace';
    g.fillText(CATEGORY_LABELS[category] || category, 20, 52);
    g.textAlign = 'right';
    g.fillStyle = 'rgba(226,232,240,.55)';
    g.fillText('CAMERA · 640×480 · JPEG', w - 20, h - 22);
    g.textAlign = 'left';
    g.fillStyle = 'rgba(56,189,248,.35)';
    g.strokeStyle = 'rgba(56,189,248,.35)';
    g.strokeRect(14, 14, w - 28, h - 28);
  }

  function roundRect(g, x, y, w, h, r) {
    g.beginPath();
    g.moveTo(x + r, y);
    g.arcTo(x + w, y, x + w, y + h, r);
    g.arcTo(x + w, y + h, x, y + h, r);
    g.arcTo(x, y + h, x, y, r);
    g.arcTo(x, y, x + w, y, r);
    g.closePath();
  }

  function wheel(g, cx, cy, r) {
    g.fillStyle = '#0B0D13';
    g.beginPath(); g.arc(cx, cy, r, 0, Math.PI * 2); g.fill();
    g.fillStyle = '#8C93A0';
    g.beginPath(); g.arc(cx, cy, r * 0.42, 0, Math.PI * 2); g.fill();
  }

  function ensureSample(category) {
    if (!sampleCanvases[category]) {
      var canvas = document.createElement('canvas');
      canvas.width = 640;
      canvas.height = 480;
      drawSampleScene(category, canvas);
      sampleCanvases[category] = canvas;
      sampleDataUrls[category] = canvas.toDataURL('image/jpeg', 0.88);
    }
    return sampleCanvases[category];
  }

  /* ------------------------------------------------------------------
   * UI helpers
   * ------------------------------------------------------------------ */
  function setLed(node, className, blink) {
    if (!node) { return; }
    node.classList.remove('on-green', 'on-cyan', 'on-amber', 'on-red', 'blink');
    if (className) { node.classList.add(className); }
    if (blink) { node.classList.add('blink'); }
  }

  function showAlert(type, title, detail) {
    if (!dom.lcdAlert) { return; }
    dom.lcdAlert.className = 'lcd-alert ' + type;
    dom.lcdAlert.innerHTML = '<strong>' + A.esc(title) + '</strong><span>' + A.esc(detail) + '</span>' +
      '<span class="mono">PRESS NEW / RESET TO START ANOTHER REPORT</span>';
    dom.lcdAlert.hidden = false;
  }

  function clearAlert() {
    if (dom.lcdAlert) { dom.lcdAlert.hidden = true; dom.lcdAlert.innerHTML = ''; }
  }

  function flash() {
    if (!dom.lcdFlash) { return; }
    dom.lcdFlash.classList.remove('go');
    void dom.lcdFlash.offsetWidth;
    dom.lcdFlash.classList.add('go');
  }

  function updateBufferUi() {
    var count = state.photos.length;
    if (dom.sdCount) { dom.sdCount.textContent = count + ' photo' + (count === 1 ? '' : 's'); }
    if (dom.lcdBuffer) { dom.lcdBuffer.textContent = 'TEMP SD: ' + count + ' photo(s)'; }
    var tele = el('teleBuffer');
    if (tele) { tele.textContent = count + ' photo(s)'; }

    if (!dom.sdThumbs) { return; }
    if (!count) {
      dom.sdThumbs.innerHTML = '<div class="sd-empty">No buffered photos</div>';
      return;
    }
    dom.sdThumbs.innerHTML = '';
    state.photos.forEach(function (photo, index) {
      var wrap = document.createElement('div');
      wrap.className = 'sd-thumb';
      var img = document.createElement('img');
      img.src = photo.url;
      img.alt = 'Buffered photo ' + (index + 1);
      var remove = document.createElement('button');
      remove.type = 'button';
      remove.textContent = '×';
      remove.title = 'Discard this buffered photo';
      remove.addEventListener('click', function () { removePhoto(index); });
      wrap.appendChild(img);
      wrap.appendChild(remove);
      dom.sdThumbs.appendChild(wrap);
    });
  }

  function removePhoto(index) {
    var photo = state.photos[index];
    if (!photo) { return; }
    URL.revokeObjectURL(photo.url);
    state.photos.splice(index, 1);
    updateBufferUi();
    if (dom.sdStatus) { dom.sdStatus.textContent = 'Photo discarded from temporary MicroSD buffer'; }
  }

  function clearBuffer(confirmed) {
    state.photos.forEach(function (photo) { URL.revokeObjectURL(photo.url); });
    state.photos = [];
    updateBufferUi();
    if (confirmed && dom.sdAckBadge) {
      dom.sdAckBadge.className = 'sync-badge ok';
      dom.sdAckBadge.textContent = '✓ Server Confirmed Receipt → Temporary MicroSD Photos Deleted';
    }
  }

  function updateTelemetry() {
    var device = state.device;
    if (el('teleDevice')) { el('teleDevice').textContent = device ? device.code : '—'; }
    if (el('teleGps')) {
      el('teleGps').textContent = state.gps
        ? 'FIX · ' + state.preset.lat.toFixed(6) + ', ' + state.preset.lng.toFixed(6)
        : 'NO FIX · LOCATION UNAVAILABLE';
    }
    if (el('teleTime')) { el('teleTime').textContent = state.timeSource === 'GNSS' ? 'GNSS (NEO-M8N)' : 'RTC (DS3231 backup)'; }
    if (el('teleLte')) {
      el('teleLte').textContent = state.simStatus !== 'ACTIVE'
        ? 'NO SIM · OFFLINE'
        : (networkLabel() + ' · ' + state.signal + ' dBm');
    }
    if (el('teleSim')) {
      el('teleSim').textContent = simLabel() + ' · ' + state.simCarrier + ' · ' + formatBytes(state.dataUsage) + ' / ' + state.dataAllowance + ' MB';
    }
    if (el('teleAck')) { el('teleAck').textContent = state.lastAck || '—'; }
    if (el('telemetryState')) {
      el('telemetryState').textContent = state.busy ? 'TRANSMITTING' : (state.category ? 'REPORT ACTIVE' : 'STANDBY');
      el('telemetryState').className = 'badge mono ' + (state.busy ? 'badge-warn' : (state.category ? 'badge-accent' : 'badge-neutral'));
    }
    if (dom.lcdDevice) { dom.lcdDevice.textContent = device ? device.code : 'AGAPAY-01'; }
    if (dom.lcdGps) {
      dom.lcdGps.textContent = state.gps ? 'GNSS · FIX' : 'GNSS · NO FIX';
      dom.lcdGps.classList.toggle('warn', !state.gps);
    }
    if (dom.lcdPower) {
      dom.lcdPower.textContent = 'BAT ' + state.battery + '% · ' +
        (state.simStatus !== 'ACTIVE' ? 'NO SIM' : (state.networkStatus === 'OFFLINE' ? 'NO CARRIER' : (state.networkStatus === 'WEAK' ? 'LTE WEAK' : '4G LTE')));
    }

    // Specific location on the TFT LCD (only when a GNSS fix is active)
    if (dom.lcdAddress) {
      var showAddress = state.gps && state.category;
      dom.lcdAddress.hidden = !showAddress;
      if (showAddress) { dom.lcdAddress.textContent = currentAddress(); }
    }
    if (el('addressHelp')) {
      el('addressHelp').innerHTML = state.gps
        ? '<strong>Transmitted address:</strong> ' + A.esc(currentAddress()) +
          ' <span class="mono">(' + state.preset.lat.toFixed(6) + ', ' + state.preset.lng.toFixed(6) + ')</span>'
        : '<strong>Location Unavailable</strong> — no GNSS fix, so no address is transmitted (never 0, 0).';
    }

    // Data usage meter on the demo panel
    if (el('demoDataUsage')) {
      el('demoDataUsage').textContent = formatBytes(state.dataUsage) + ' / ' + state.dataAllowance + ' MB';
    }
    if (el('demoDataFill')) {
      var pct = state.dataAllowance > 0 ? Math.min(100, Math.round((state.dataUsage / 1048576) / state.dataAllowance * 100)) : 0;
      el('demoDataFill').style.width = pct + '%';
      el('demoDataFill').className = 'data-fill' + (pct >= 90 ? ' is-critical' : (pct >= 70 ? ' is-warn' : ''));
    }

    // LEDs
    setLed(dom.ledPwr, 'on-green', false);
    setLed(dom.ledGnss, state.gps ? 'on-green' : 'on-amber', !state.gps);
    setLed(dom.ledLte, state.simStatus !== 'ACTIVE' ? 'on-red' : (state.networkStatus === 'CONNECTED' ? 'on-cyan' : (state.networkStatus === 'WEAK' ? 'on-amber' : 'on-red')), state.networkStatus !== 'CONNECTED' || state.simStatus !== 'ACTIVE');

    // GPS / LTE help
    if (dom.gpsHelp) {
      dom.gpsHelp.textContent = state.gps
        ? 'Fix available — reports carry the specific address and plot on the dashboard map at ' + state.preset.lat.toFixed(4) + ', ' + state.preset.lng.toFixed(4) + '.'
        : 'No fix — the report is still accepted (cellular permitting) and the dashboard shows “Location Unavailable”, never 0, 0.';
    }
    if (dom.lteHelp) {
      if (state.simStatus !== 'ACTIVE') {
        dom.lteHelp.textContent = 'No active SIM card — submission will fail cleanly. No SMS fallback, no offline queueing; MicroSD photos remain unsent.';
      } else if (state.networkStatus === 'OFFLINE') {
        dom.lteHelp.textContent = 'Network outage — submission will fail cleanly. No SMS fallback, no offline queueing; MicroSD photos remain unsent.';
      } else if (state.networkStatus === 'WEAK') {
        dom.lteHelp.textContent = 'Weak LTE signal (' + state.signal + ' dBm) — transmissions still complete but may take longer.';
      } else {
        dom.lteHelp.textContent = 'Uplink ready. Reports transmit immediately over ' + state.simCarrier + ' (' + state.networkType + ').';
      }
    }
    if (dom.demoEnvBadge) {
      dom.demoEnvBadge.textContent = (state.gps ? 'GNSS FIX' : 'NO GNSS') + ' · ' + simLabel() + ' · ' + networkLabel();
    }
  }

  function updateClock() {
    var now = new Date();
    var time;
    try {
      time = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(now);
    } catch (e) {
      time = now.toLocaleTimeString();
    }
    if (dom.lcdClock) { dom.lcdClock.textContent = time + ' ' + (state.timeSource === 'GNSS' ? 'GNSS' : 'RTC'); }
  }

  /* ------------------------------------------------------------------
   * Camera handling
   * ------------------------------------------------------------------ */
  function setMode(mode) {
    state.mode = mode;
    var cam = el('modeCameraBtn');
    var smp = el('modeSampleBtn');
    if (cam) { cam.classList.toggle('is-on', mode === 'camera'); }
    if (smp) { smp.classList.toggle('is-on', mode === 'sample'); }

    if (mode === 'sample') {
      stopCamera();
      showSampleFrame();
      if (dom.sdStatus) { dom.sdStatus.textContent = 'Sample incident feed active for demonstration'; }
    } else if (state.category) {
      startCamera();
    }
  }

  function showSampleFrame() {
    if (state.category) {
      ensureSample(state.category);
      if (dom.sampleFrame) {
        dom.sampleFrame.src = sampleDataUrls[state.category];
        dom.sampleFrame.hidden = false;
      }
    }
    if (dom.video) { dom.video.hidden = true; }
  }

  async function startCamera() {
    if (state.mode !== 'camera' || !state.category) { return; }
    if (state.stream) {
      if (dom.video) { dom.video.hidden = false; }
      if (dom.sampleFrame) { dom.sampleFrame.hidden = true; }
      return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setMode('sample');
      A.toast('Webcam unavailable', 'This browser cannot access a camera. Switched to the built-in sample incident feed.', { accent: '#F59E0B' });
      return;
    }
    try {
      var stream = await navigator.mediaDevices.getUserMedia({
        video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'environment' },
        audio: false
      });
      state.stream = stream;
      if (dom.video) {
        dom.video.srcObject = stream;
        dom.video.hidden = false;
        await dom.video.play().catch(function () {});
      }
      if (dom.sampleFrame) { dom.sampleFrame.hidden = true; }
      if (dom.sdStatus) { dom.sdStatus.textContent = 'Live camera preview active on the 2.4" TFT LCD'; }
    } catch (error) {
      setMode('sample');
      if (dom.sdStatus) { dom.sdStatus.textContent = 'Camera unavailable — using built-in sample incident feed'; }
      A.toast('Camera unavailable', 'Permission denied or no webcam found. The built-in sample incident feed is active instead.', { accent: '#F59E0B', duration: 7000 });
    }
  }

  function stopCamera() {
    if (state.stream) {
      state.stream.getTracks().forEach(function (track) { track.stop(); });
      state.stream = null;
    }
    if (dom.video) {
      dom.video.srcObject = null;
      dom.video.hidden = true;
    }
  }

  /* ------------------------------------------------------------------
   * Category selection
   * ------------------------------------------------------------------ */
  function selectCategory(category) {
    if (state.busy) { return; }
    if (state.category) {
      if (state.category === category) { return; }
      A.toast('Category locked', 'This report is already locked to ' + state.category + '. Changing category requires a new report (NEW / RESET).', { accent: '#F59E0B' });
      return;
    }
    state.category = category;
    clearAlert();

    Array.prototype.forEach.call(document.querySelectorAll('.hw-btn[data-category]'), function (button) {
      var isChosen = button.getAttribute('data-category') === category;
      button.classList.toggle('is-active', isChosen);
      button.classList.toggle('is-locked', !isChosen);
    });

    if (dom.lcdBanner) {
      dom.lcdBanner.hidden = false;
      dom.lcdBanner.style.background = CATEGORY_COLORS[category];
      dom.lcdBannerText.textContent = CATEGORY_LABELS[category];
      dom.lcdBannerMeta.textContent = 'CATEGORY LOCKED';
    }
    if (dom.lcdIdle) { dom.lcdIdle.hidden = true; }
    if (dom.lcdReticle) { dom.lcdReticle.hidden = false; }
    if (dom.lcdRec) { dom.lcdRec.hidden = false; }
    if (dom.lcdPower) { /* refreshed by updateTelemetry */ }

    ensureSample(category);
    if (state.mode === 'camera') {
      startCamera();
      if (dom.sdStatus) { dom.sdStatus.textContent = 'Camera awake — short press CAMERA to store a photo in the MicroSD buffer'; }
    } else {
      showSampleFrame();
    }

    updateTelemetry();
    A.toast('Category locked', CATEGORY_LABELS[category] + ' selected. Camera preview is now active.', { accent: CATEGORY_COLORS[category], duration: 4500 });
  }

  /* ------------------------------------------------------------------
   * Capture
   * ------------------------------------------------------------------ */
  function drawCover(ctx, source, sw, sh) {
    var targetRatio = 4 / 3;
    var sourceRatio = sw / sh;
    var cropW = sw;
    var cropH = sh;
    if (sourceRatio > targetRatio) {
      cropW = sh * targetRatio;
    } else {
      cropH = sw / targetRatio;
    }
    var sx = (sw - cropW) / 2;
    var sy = (sh - cropH) / 2;
    ctx.drawImage(source, sx, sy, cropW, cropH, 0, 0, ctx.canvas.width, ctx.canvas.height);
  }

  function capturePhoto() {
    if (state.busy) { return; }
    if (!state.category) {
      showAlert('fail', 'NO CATEGORY SELECTED', 'Choose Police, Medical, or Fire. The camera activates once a category is locked.');
      A.toast('Select a category first', 'The camera wakes automatically after a category is chosen.', { accent: '#F59E0B' });
      return;
    }
    var canvas = dom.canvas;
    if (!canvas) { return; }
    var ctx = canvas.getContext('2d');
    canvas.width = 640;
    canvas.height = 480;
    ctx.fillStyle = '#05080F';
    ctx.fillRect(0, 0, canvas.width, canvas.height);

    if (state.mode === 'camera' && dom.video && dom.video.readyState >= 2 && dom.video.videoWidth) {
      drawCover(ctx, dom.video, dom.video.videoWidth, dom.video.videoHeight);
    } else {
      var sample = ensureSample(state.category);
      ctx.drawImage(sample, 0, 0, canvas.width, canvas.height);
      state.modeUsedSample = true;
    }

    flash();

    canvas.toBlob(function (blob) {
      if (!blob) { return; }
      state.photos.push({
        blob: blob,
        url: URL.createObjectURL(blob),
        size: blob.size,
        capturedAt: new Date().toISOString()
      });
      updateBufferUi();
      if (dom.sdAckBadge) { dom.sdAckBadge.textContent = ''; dom.sdAckBadge.className = 'sync-badge'; }
      if (dom.sdStatus) {
        dom.sdStatus.textContent = 'Photo ' + state.photos.length + ' stored temporarily on MicroSD (unsent)';
      }
      updateTelemetry();
    }, 'image/jpeg', 0.86);
  }

  /* ------------------------------------------------------------------
   * API console
   * ------------------------------------------------------------------ */
  function logApi(method, status, ms, payload, extraNote) {
    if (!dom.apiConsole) { return; }
    var empty = dom.apiConsole.querySelector('.api-empty');
    if (empty) { empty.remove(); }

    var entry = document.createElement('div');
    entry.className = 'api-entry';

    var head = document.createElement('div');
    head.className = 'api-head';

    var time = document.createElement('span');
    time.textContent = new Date().toLocaleTimeString('en-PH', { hour12: false });

    var route = document.createElement('span');
    route.textContent = 'POST /api/submit_report.php · ' + method;

    var statusEl = document.createElement('span');
    var statusClass = status >= 200 && status < 300 ? 'code-ok' : (status === 0 ? 'code-neutral' : 'code-bad');
    statusEl.className = statusClass;
    statusEl.textContent = status === 0 ? 'NO CARRIER · 0 ms' : status + ' · ' + ms + ' ms';

    head.appendChild(time);
    head.appendChild(route);
    head.appendChild(statusEl);
    entry.appendChild(head);

    if (extraNote) {
      var note = document.createElement('div');
      note.style.color = '#FCD34D';
      note.textContent = extraNote;
      entry.appendChild(note);
    }

    var pre = document.createElement('pre');
    try {
      pre.textContent = JSON.stringify(payload, null, 2);
    } catch (e) {
      pre.textContent = String(payload);
    }
    entry.appendChild(pre);

    dom.apiConsole.insertBefore(entry, dom.apiConsole.firstChild);
    while (dom.apiConsole.children.length > 18) {
      dom.apiConsole.removeChild(dom.apiConsole.lastChild);
    }
  }

  function logBoot() {
    logApi('BOOT', 200, 0, {
      firmware: 'AGAPAY v1.0 (ESP32-S3)',
      device: state.device ? state.device.code : 'AGAPAY-01',
      gnss: 'u-blox NEO-M8N',
      cellular: 'SIMCom A7670SA',
      rtc: 'DS3231',
      categories: ['Police Assistance', 'Medical Assistance', 'Fire Assistance'],
      note: 'Awaiting category selection. Camera activates automatically.'
    });
  }

  /* ------------------------------------------------------------------
   * Transmission
   * ------------------------------------------------------------------ */
  function phtNowIso() {
    var formatted;
    try {
      formatted = new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false
      }).format(new Date());
    } catch (e) {
      formatted = new Date().toISOString().slice(0, 19).replace('T', ' ');
    }
    return formatted.replace(' ', 'T') + '+08:00';
  }

  function setBusy(busy) {
    state.busy = busy;
    if (dom.cameraBtn) { dom.cameraBtn.disabled = busy; }
    if (dom.sosBtn) { dom.sosBtn.disabled = busy; }
    if (dom.submitAssist) { dom.submitAssist.disabled = busy; }
    updateTelemetry();
  }

  function onConfirmed(payload, ms) {
    state.lastAck = payload.report_id;
    if (typeof payload.data_usage_bytes === 'number') { state.dataUsage = payload.data_usage_bytes; }
    if (typeof payload.data_allowance_mb === 'number') { state.dataAllowance = payload.data_allowance_mb; }
    clearBuffer(true);
    if (dom.sdStatus) { dom.sdStatus.textContent = 'Transmission acknowledged — temporary MicroSD buffer cleared'; }
    setLed(dom.ledAck, 'on-green', false);

    showAlert('ok', 'REPORT CONFIRMED RECEIVED', payload.report_id + ' · ' + payload.photos_saved + ' photo(s) saved · server ' + payload.server_received_at);
    if (dom.lcdAckNote) { dom.lcdAckNote.textContent = ''; }

    updateTelemetry();
    A.toast('Server confirmed receipt', payload.report_id + ' committed with ' + payload.photos_saved + ' photo(s) in ' + ms + ' ms. MicroSD buffer released.', { accent: '#22C55E', duration: 8000 });
  }

  function onRejected(message, status) {
    setLed(dom.ledAck, 'on-red', false);
    showAlert('fail', status === 0 ? 'TRANSMISSION FAILED' : 'TRANSMISSION REJECTED', message);
    if (dom.sdStatus) { dom.sdStatus.textContent = 'Photos retained in temporary MicroSD — not deleted'; }
    updateTelemetry();
    A.toast('Transmission not confirmed', message, { accent: '#EF4444', duration: 8000 });
  }

  async function transmit(method) {
    if (state.busy) { return; }
    if (!state.category) {
      showAlert('fail', 'NO CATEGORY SELECTED', 'Select Police, Medical, or Fire assistance before transmitting.');
      A.toast('Select a category', 'AGAPAY requires one of the three fixed assistance categories.', { accent: '#F59E0B' });
      return;
    }
    if (!state.device || !state.device.active || !state.device.token) {
      A.toast('Device not ready', 'This carabiner unit is inactive or has no demo token. Rotate a token in Carabiner Units.', { accent: '#EF4444' });
      return;
    }

    clearAlert();

    if (state.simStatus !== 'ACTIVE' || state.networkStatus === 'OFFLINE') {
      var reason = state.simStatus !== 'ACTIVE' ? 'no_active_sim' : 'no_cellular_data';
      setLed(dom.ledLte, 'on-red', true);
      setLed(dom.ledAck, 'on-red', true);
      logApi(method, 0, 0, {
        status: 'transmission_failed',
        reason: reason,
        sim_status: state.simStatus,
        network_status: state.networkStatus,
        sms_fallback: false,
        offline_queue: false,
        can_delete_temp_sd: false,
        buffered_photos_retained: state.photos.length
      }, 'SIMCom A7670SA reports ' + (state.simStatus !== 'ACTIVE' ? 'NO SIM / SIM ERROR' : 'NO CARRIER') + ' — request never left the device.');
      onRejected('Transmission Failed: No active SIM / cellular data unavailable. No SMS fallback or offline queueing.', 0);
      setTimeout(function () { setLed(dom.ledLte, 'on-red', state.networkStatus !== 'CONNECTED'); }, 2400);
      return;
    }

    var form = new FormData();
    form.append('category', state.category);
    form.append('reporting_method', method);
    form.append('gps_available', state.gps ? '1' : '0');
    if (state.gps) {
      form.append('latitude', state.preset.lat.toFixed(6));
      form.append('longitude', state.preset.lng.toFixed(6));
      form.append('gps_accuracy_m', String(state.preset.acc));
      form.append('gps_satellites', String(state.preset.sats));
      form.append('location_label', state.preset.label);
      form.append('location_address', currentAddress());
    }
    form.append('time_source', state.timeSource);
    form.append('device_created_at', phtNowIso());
    form.append('battery_percent', String(state.battery));
    form.append('signal_strength_dbm', String(state.signal));
    form.append('cellular_network', state.networkType + ' (' + state.simCarrier + ')');
    form.append('sim_status', state.simStatus);
    form.append('sim_carrier', state.simCarrier);
    form.append('network_type', state.networkType);
    form.append('network_status', state.networkStatus);

    state.photos.forEach(function (photo, index) {
      form.append('photos[]', photo.blob, 'agapay-photo-' + (index + 1) + '.jpg');
    });

    setBusy(true);
    setLed(dom.ledAck, 'on-cyan', true);
    var started = performance.now();

    try {
      var response = await fetch('./api/submit_report.php', {
        method: 'POST',
        body: form,
        headers: {
          'X-Device-Code': state.device.code,
          'X-Device-Token': state.device.token,
          'Accept': 'application/json'
        }
      });
      var ms = Math.round(performance.now() - started);
      var payload;
      try {
        payload = await response.json();
      } catch (e) {
        payload = { error: 'non_json_response', http_status: response.status };
      }
      logApi(method, response.status, ms, payload);

      if (response.ok && payload.status === 'confirmed_received' && payload.can_delete_temp_sd === true) {
        onConfirmed(payload, ms);
      } else {
        onRejected(payload.message || 'The server did not confirm receipt. Temporary photos were retained.', response.status);
      }
    } catch (error) {
      var failMs = Math.round(performance.now() - started);
      logApi(method, 0, failMs, {
        status: 'network_error',
        message: error.message,
        can_delete_temp_sd: false,
        buffered_photos_retained: state.photos.length
      }, 'Request did not reach the API.');
      onRejected('Network error — the report did not reach the server. Photos remain in the temporary MicroSD buffer.', 0);
    } finally {
      setBusy(false);
    }
  }

  /* ------------------------------------------------------------------
   * Long-press CAMERA
   * ------------------------------------------------------------------ */
  var hold = { active: false, fired: false, start: 0, raf: 0, timer: 0 };

  function holdProgress() {
    if (!hold.active) { return; }
    var pct = Math.min(100, ((performance.now() - hold.start) / HOLD_MS) * 100);
    if (dom.cameraBtn) { dom.cameraBtn.style.setProperty('--p', String(pct)); }
    if (pct < 100) { hold.raf = requestAnimationFrame(holdProgress); }
  }

  function beginHold(event) {
    if (state.busy) { return; }
    if (event) { event.preventDefault(); }
    hold.active = true;
    hold.fired = false;
    hold.start = performance.now();
    if (dom.cameraBtn) {
      dom.cameraBtn.classList.add('is-holding', 'is-pressed');
      dom.cameraBtn.style.setProperty('--p', '0');
    }
    hold.raf = requestAnimationFrame(holdProgress);
    hold.timer = window.setTimeout(function () {
      hold.fired = true;
      endHoldVisual();
      transmit('CAMERA');
    }, HOLD_MS);
  }

  function endHoldVisual() {
    hold.active = false;
    if (hold.timer) { clearTimeout(hold.timer); hold.timer = 0; }
    if (hold.raf) { cancelAnimationFrame(hold.raf); hold.raf = 0; }
    if (dom.cameraBtn) {
      dom.cameraBtn.classList.remove('is-holding', 'is-pressed');
      dom.cameraBtn.style.setProperty('--p', '0');
    }
  }

  function finishHold() {
    if (!hold.active) { return; }
    var elapsed = performance.now() - hold.start;
    var fired = hold.fired;
    endHoldVisual();
    if (!fired && elapsed < HOLD_MS) {
      capturePhoto();
    }
  }

  if (dom.cameraBtn) {
    dom.cameraBtn.addEventListener('pointerdown', beginHold);
    dom.cameraBtn.addEventListener('keydown', function (event) {
      if (event.key === ' ' || event.key === 'Enter') {
        event.preventDefault();
        if (!event.repeat) { beginHold(event); }
      }
    });
    dom.cameraBtn.addEventListener('keyup', function (event) {
      if (event.key === ' ' || event.key === 'Enter') {
        event.preventDefault();
        finishHold();
      }
    });
  }
  window.addEventListener('pointerup', finishHold);
  window.addEventListener('pointercancel', function () { endHoldVisual(); });

  if (dom.submitAssist) {
    dom.submitAssist.addEventListener('click', function () { transmit('CAMERA'); });
  }
  if (dom.sosBtn) {
    dom.sosBtn.addEventListener('click', function () { transmit('ONE_TOUCH_SOS'); });
  }
  if (dom.newBtn) {
    dom.newBtn.addEventListener('click', function () {
      if (state.busy) { return; }
      state.category = null;
      state.lastAck = null;
      stopCamera();
      clearBuffer(false);
      clearAlert();
      setLed(dom.ledAck, null, false);
      if (dom.lcdBanner) { dom.lcdBanner.hidden = true; }
      if (dom.lcdReticle) { dom.lcdReticle.hidden = true; }
      if (dom.lcdRec) { dom.lcdRec.hidden = true; }
      if (dom.lcdIdle) { dom.lcdIdle.hidden = false; }
      if (dom.sampleFrame) { dom.sampleFrame.hidden = true; }
      if (dom.sdStatus) { dom.sdStatus.textContent = 'Awaiting capture…'; }
      if (dom.sdAckBadge) { dom.sdAckBadge.textContent = ''; dom.sdAckBadge.className = 'sync-badge'; }
      Array.prototype.forEach.call(document.querySelectorAll('.hw-btn[data-category]'), function (button) {
        button.classList.remove('is-active', 'is-locked');
      });
      updateTelemetry();
      A.toast('New report ready', 'Category lock cleared and temporary MicroSD buffer emptied.', { accent: '#38BDF8', duration: 4000 });
    });
  }

  /* ------------------------------------------------------------------
   * Environment controls
   * ------------------------------------------------------------------ */
  Array.prototype.forEach.call(document.querySelectorAll('input[name="gpsState"]'), function (radio) {
    radio.addEventListener('change', function () {
      state.gps = radio.value === 'valid';
      Array.prototype.forEach.call(document.querySelectorAll('#presetGrid .preset-btn'), function (button) {
        button.disabled = !state.gps;
      });
      updateTelemetry();
      if (!state.gps) {
        A.toast('GNSS unavailable', 'Reports will transmit without coordinates (cellular permitting) and appear as “Location Unavailable”.', { accent: '#F59E0B', duration: 6000 });
      }
    });
  });

  Array.prototype.forEach.call(document.querySelectorAll('#presetGrid .preset-btn'), function (button) {
    button.addEventListener('click', function () {
      if (!state.gps) { return; }
      state.preset = {
        lat: parseFloat(button.getAttribute('data-lat')),
        lng: parseFloat(button.getAttribute('data-lng')),
        label: button.getAttribute('data-label'),
        address: button.getAttribute('data-address') || button.getAttribute('data-label'),
        acc: parseFloat(button.getAttribute('data-acc')),
        sats: parseInt(button.getAttribute('data-sats'), 10)
      };
      if (customAddressInput) { customAddressInput.value = ''; }
      state.customAddress = '';
      Array.prototype.forEach.call(document.querySelectorAll('#presetGrid .preset-btn'), function (other) {
        other.classList.toggle('is-on', other === button);
      });
      state.signal = -68 - Math.round(Math.random() * 8);
      updateTelemetry();
    });
  });

  Array.prototype.forEach.call(document.querySelectorAll('input[name="timeSource"]'), function (radio) {
    radio.addEventListener('change', function () {
      state.timeSource = radio.value;
      updateTelemetry();
      updateClock();
      A.toast('Time source set', state.timeSource === 'GNSS'
        ? 'NEO-M8N GNSS supplies the device timestamp.'
        : 'DS3231 RTC supplies the backup device timestamp (labeled RTC on the dashboard).', { accent: '#38BDF8', duration: 4500 });
    });
  });

  /* SIM / network controls -------------------------------------------------- */
  function reflectSimControls() {
    Array.prototype.forEach.call(document.querySelectorAll('input[name="simState"]'), function (radio) {
      radio.checked = radio.value === state.simStatus;
    });
    var networkValue = state.networkStatus === 'OFFLINE' ? 'OFFLINE' : (state.networkStatus === 'WEAK' ? 'WEAK' : 'STRONG');
    Array.prototype.forEach.call(document.querySelectorAll('input[name="networkState"]'), function (radio) {
      radio.checked = radio.value === networkValue;
    });
    var carrier = el('simCarrier');
    if (carrier) { carrier.value = state.simCarrier; }
  }

  function syncDeviceState() {
    if (!state.device || !state.device.active) { return; }
    fetch('./api/device_status.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrf,
        'Accept': 'application/json'
      },
      body: JSON.stringify({
        action: 'update',
        device_code: state.device.code,
        sim_status: state.simStatus,
        sim_number: state.device.sim_number || '',
        sim_carrier: state.simCarrier,
        network_type: state.networkType,
        network_status: state.networkStatus,
        signal_strength_dbm: state.signal,
        data_allowance_mb: state.dataAllowance
      })
    }).then(function (response) { return response.json(); }).then(function (data) {
      if (data && data.ok && data.device) {
        state.device.sim_number = data.device.sim_number;
        state.dataUsage = data.device.data_usage_bytes;
        state.dataAllowance = data.device.data_allowance_mb;
        updateTelemetry();
      }
    }).catch(function () { /* offline demo — the device state stays local */ });
  }

  Array.prototype.forEach.call(document.querySelectorAll('input[name="simState"]'), function (radio) {
    radio.addEventListener('change', function () {
      state.simStatus = radio.value;
      if (state.simStatus !== 'ACTIVE' && state.networkStatus === 'CONNECTED') {
        state.networkStatus = 'OFFLINE';
        reflectSimControls();
      }
      updateTelemetry();
      syncDeviceState();
      A.toast(
        state.simStatus === 'ACTIVE' ? 'SIM card detected' : 'SIM card unavailable',
        state.simStatus === 'ACTIVE'
          ? 'SIMCom A7670SA registered on ' + state.simCarrier + '. Submissions are enabled.'
          : 'Transmission will fail cleanly — no SMS fallback, no offline queueing; buffered MicroSD photos stay unsent.',
        { accent: state.simStatus === 'ACTIVE' ? '#10B981' : '#EF4444', duration: 6000 }
      );
    });
  });

  var simCarrierSelect = el('simCarrier');
  if (simCarrierSelect) {
    simCarrierSelect.addEventListener('change', function () {
      state.simCarrier = simCarrierSelect.value;
      updateTelemetry();
      syncDeviceState();
    });
  }

  Array.prototype.forEach.call(document.querySelectorAll('input[name="networkState"]'), function (radio) {
    radio.addEventListener('change', function () {
      if (radio.value === 'STRONG') {
        state.networkStatus = 'CONNECTED';
        state.signal = -68;
      } else if (radio.value === 'WEAK') {
        state.networkStatus = 'WEAK';
        state.signal = -105;
      } else {
        state.networkStatus = 'OFFLINE';
        state.signal = -120;
      }
      state.lte = state.networkStatus !== 'OFFLINE';
      updateTelemetry();
      syncDeviceState();
    });
  });

  var customAddressInput = el('customAddress');
  if (customAddressInput) {
    customAddressInput.addEventListener('input', function () {
      state.customAddress = customAddressInput.value;
      updateTelemetry();
    });
  }

  Array.prototype.forEach.call(document.querySelectorAll('.lcd-mode button'), function (button) {
    button.addEventListener('click', function () {
      var mode = button.getAttribute('data-mode');
      if (mode === state.mode) { return; }
      setMode(mode);
    });
  });

  if (dom.deviceSelect) {
    dom.deviceSelect.addEventListener('change', function () {
      var found = config.find(function (device) { return device.code === dom.deviceSelect.value; });
      state.device = found || null;
      applyDeviceTelemetry(found);
      state.category = null;
      stopCamera();
      clearBuffer(false);
      clearAlert();
      if (dom.lcdIdle) { dom.lcdIdle.hidden = false; }
      if (dom.lcdBanner) { dom.lcdBanner.hidden = true; }
      if (dom.lcdReticle) { dom.lcdReticle.hidden = true; }
      if (dom.lcdRec) { dom.lcdRec.hidden = true; }
      Array.prototype.forEach.call(document.querySelectorAll('.hw-btn[data-category]'), function (button) {
        button.classList.remove('is-active', 'is-locked');
      });
      updateTelemetry();
      if (!state.device || !state.device.active || !state.device.token) {
        A.toast('Unit unavailable', 'This unit is inactive or has no demo token. Rotate a token in Carabiner Units.', { accent: '#EF4444' });
      }
    });
  }

  if (el('clearConsole')) {
    el('clearConsole').addEventListener('click', function () {
      dom.apiConsole.innerHTML = '<div class="api-empty">Console cleared. Waiting for the next transmission…</div>';
    });
  }

  /* ------------------------------------------------------------------
   * Boot
   * ------------------------------------------------------------------ */
  function applyDeviceTelemetry(device) {
    if (!device) { return; }
    if (device.sim_status) { state.simStatus = device.sim_status; }
    if (device.sim_carrier) { state.simCarrier = device.sim_carrier; }
    if (device.network_type) { state.networkType = device.network_type; }
    if (device.network_status) { state.networkStatus = device.network_status; }
    state.signal = typeof device.signal_strength_dbm === 'number' ? device.signal_strength_dbm : -68;
    state.dataUsage = Number(device.data_usage_bytes || 0);
    state.dataAllowance = Number(device.data_allowance_mb || 500);
    state.lte = state.networkStatus !== 'OFFLINE';
    reflectSimControls();
  }

  var firstDevice = config.find(function (device) { return device.active && device.token; }) || config[0] || null;
  state.device = firstDevice;
  if (dom.deviceSelect && firstDevice) { dom.deviceSelect.value = firstDevice.code; }
  state.battery = 72 + Math.round(Math.random() * 20);
  applyDeviceTelemetry(firstDevice);

  updateTelemetry();
  updateBufferUi();
  updateClock();
  clockTimer = setInterval(updateClock, 1000);
  ['Police Assistance', 'Medical Assistance', 'Fire Assistance'].forEach(ensureSample);
  logBoot();

  if (firstDevice && (!firstDevice.active || !firstDevice.token)) {
    A.toast('Demo unit not ready', 'The selected carabiner unit is inactive or has no demo token. Use Carabiner Units to rotate one.', { accent: '#EF4444', duration: 9000 });
  }
})();
