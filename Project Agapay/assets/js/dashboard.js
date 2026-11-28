/* =====================================================================
   AGAPAY — Monitoring dashboard
   Polling feed, KPI cards, Leaflet map, report drawer, manual review.
   ===================================================================== */
(function () {
  'use strict';

  var A = window.AGAPAY;
  var esc = A.esc;
  var fmt = A.formatPht;

  var CATEGORY_COLORS = {
    'Police Assistance': '#3B82F6',
    'Medical Assistance': '#10B981',
    'Fire Assistance': '#EF4444'
  };
  var CATEGORY_BADGE = {
    'Police Assistance': 'badge-cat-police',
    'Medical Assistance': 'badge-cat-medical',
    'Fire Assistance': 'badge-cat-fire'
  };

  var BINAN_CENTER = [14.3422, 121.0807];
  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

  var state = {
    reports: [],
    known: new Set(),
    firstLoad: true,
    live: localStorage.getItem('agapay.liveSync') !== 'off',
    pollTimer: null,
    activeReport: null,
    map: null,
    markers: null,
    markerMap: {},
    tilesLoaded: 0,
    tileErrors: 0,
    fetchController: null
  };

  /* ---------------- Live sync preference ---------------- */
  var liveToggle = document.getElementById('liveSyncToggle');
  if (liveToggle) {
    liveToggle.checked = state.live;
    liveToggle.addEventListener('change', function () {
      state.live = liveToggle.checked;
      try { localStorage.setItem('agapay.liveSync', state.live ? 'on' : 'off'); } catch (e) {}
      updateSyncState();
      schedulePolling();
    });
  }

  function updateSyncState() {
    var badge = document.getElementById('syncState');
    if (!badge) { return; }
    if (state.live) {
      badge.className = 'badge badge-accent';
      badge.innerHTML = '<span class="badge-dot" style="background:#38BDF8"></span> Syncing · 3s';
    } else {
      badge.className = 'badge badge-neutral';
      badge.innerHTML = '<span class="badge-dot" style="background:#94A3B8"></span> Paused';
    }
  }

  function schedulePolling() {
    if (state.pollTimer) { clearInterval(state.pollTimer); state.pollTimer = null; }
    if (state.live) {
      state.pollTimer = setInterval(loadReports, 3000);
    }
  }

  /* ---------------- Map ---------------- */
  var mapFallback = document.getElementById('mapFallback');

  function showMapFallback() {
    if (mapFallback) { mapFallback.classList.add('is-visible'); }
  }

  function initMap() {
    if (typeof window.L === 'undefined') {
      showMapFallback();
      return;
    }
    var el = document.getElementById('map');
    if (!el) { return; }
    try {
      state.map = L.map('map', {
        center: BINAN_CENTER,
        zoom: 14,
        zoomControl: true,
        attributionControl: true,
        preferCanvas: true
      });
      var tiles = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      });
      tiles.on('tileload', function () {
        state.tilesLoaded += 1;
        if (state.tilesLoaded === 1 && mapFallback) { mapFallback.classList.remove('is-visible'); }
      });
      tiles.on('tileerror', function () {
        state.tileErrors += 1;
        if (state.tileErrors > 6 && state.tilesLoaded === 0) { showMapFallback(); }
      });
      tiles.addTo(state.map);
      state.markers = L.layerGroup().addTo(state.map);

      state.map.on('popupopen', function (event) {
        var node = event.popup.getElement();
        if (!node) { return; }
        var link = node.querySelector('[data-inspect]');
        if (!link) { return; }
        link.addEventListener('click', function (e) {
          e.preventDefault();
          var id = Number(link.getAttribute('data-inspect'));
          var report = state.reports.find(function (r) { return r.id === id; });
          if (report) { openDrawer(report); }
        });
      });

      setTimeout(function () {
        if (state.tilesLoaded === 0) { showMapFallback(); }
      }, 7000);
    } catch (e) {
      showMapFallback();
    }
  }

  function iconFor(category) {
    var color = CATEGORY_COLORS[category] || '#38BDF8';
    return L.divIcon({
      className: '',
      html: '<div class="marker-pin" style="background:' + color + ';color:' + color + '"></div>',
      iconSize: [16, 16],
      iconAnchor: [8, 8],
      popupAnchor: [0, -10]
    });
  }

  function renderMap() {
    if (!state.map || !state.markers) { return; }
    state.markers.clearLayers();
    state.markerMap = {};
    var withGps = state.reports.filter(function (r) { return r.gps_available === 1 && r.latitude && r.longitude; });

    withGps.forEach(function (report) {
      var marker = L.marker([Number(report.latitude), Number(report.longitude)], { icon: iconFor(report.category) });
      var popup =
        '<h4>' + esc(report.report_code) + '</h4>' +
        '<div style="color:' + (CATEGORY_COLORS[report.category] || '#38BDF8') + ';font-weight:600">' + esc(report.category) + '</div>' +
        (reportAddress(report) ? '<div style="color:#E2E8F0;margin-top:3px;font-weight:500">' + esc(reportAddress(report)) + '</div>' : '') +
        '<div class="mono" style="color:#38BDF8;font-size:11px">' + esc(reportCoords(report)) + '</div>' +
        '<div style="color:#94A3B8">' + esc(report.reporting_method) + ' · ' + esc(report.time_source) + '</div>' +
        '<div style="color:#94A3B8">' + esc(fmt(report.server_received_at, false)) + '</div>' +
        '<div style="margin-top:6px"><a href="#" data-inspect="' + report.id + '">Inspect Report →</a></div>';
      marker.bindPopup(popup, { closeButton: true, maxWidth: 260 });
      marker.addTo(state.markers);
      state.markerMap[report.id] = marker;
    });

    var counter = document.getElementById('mapMarkerCount');
    if (counter) { counter.textContent = withGps.length + ' markers'; }
  }

  function focusReportOnMap(report) {
    if (!state.map || !state.markerMap[report.id]) {
      if (report.gps_available !== 1) {
        A.toast('Location Unavailable', 'This report was transmitted without a GNSS fix, so it cannot be plotted on the map.', { accent: '#F59E0B' });
      }
      return;
    }
    state.map.flyTo([Number(report.latitude), Number(report.longitude)], 16, { duration: 0.8 });
    state.markerMap[report.id].openPopup();
  }

  /* ---------------- Data loading ---------------- */
  function currentFilters() {
    return {
      q: (document.getElementById('filterQ') || {}).value || '',
      category: (document.getElementById('filterCategory') || {}).value || '',
      method: (document.getElementById('filterMethod') || {}).value || '',
      gps: (document.getElementById('filterGps') || {}).value || '',
      time_source: (document.getElementById('filterTimeSource') || {}).value || '',
      date_from: (document.getElementById('filterFrom') || {}).value || '',
      date_to: (document.getElementById('filterTo') || {}).value || ''
    };
  }

  function buildQuery(filters) {
    var params = new URLSearchParams();
    Object.keys(filters).forEach(function (key) {
      if (filters[key]) { params.set(key, filters[key]); }
    });
    return params.toString();
  }

  async function loadReports() {
    var filters = currentFilters();
    var url = './api/get_reports.php' + (buildQuery(filters) ? '?' + buildQuery(filters) : '');
    try {
      var response = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      if (response.status === 401) {
        window.location.href = './login.php';
        return;
      }
      var data = await response.json();
      if (!data.ok) { throw new Error(data.message || 'Load failed'); }

      var incoming = data.reports || [];
      var newReports = [];
      if (!state.firstLoad) {
        incoming.forEach(function (report) {
          if (!state.known.has(report.id)) { newReports.push(report); }
        });
      }
      incoming.forEach(function (report) { state.known.add(report.id); });

      state.reports = incoming;
      state.firstLoad = false;

      renderStats(data.stats);
      renderTable(incoming);
      renderFeed(incoming);
      renderMap();
      updateTableSummary(incoming, data.count);

      if (newReports.length > 0) {
        A.chime();
        newReports.slice(0, 3).forEach(function (report) {
          A.toast(
            'New transmission received',
            report.report_code + ' · ' + report.category + ' · ' + report.reporting_method +
              (report.gps_available === 1 ? '' : ' · Location Unavailable'),
            { accent: CATEGORY_COLORS[report.category], duration: 7000 }
          );
        });
      }
    } catch (error) {
      var badge = document.getElementById('syncState');
      if (badge) {
        badge.className = 'badge badge-warn';
        badge.innerHTML = '<span class="badge-dot" style="background:#F59E0B"></span> Retrying';
      }
      var body = document.getElementById('reportTableBody');
      if (body && state.firstLoad) {
        body.innerHTML = '<tr><td colspan="10" class="table-empty">Unable to reach the reporting API. Check that Apache and MySQL are running, then press Refresh.</td></tr>';
      }
    }
  }

  function n(value) { return Number(value || 0).toLocaleString(); }

  function renderStats(stats) {
    if (!stats) { return; }
    var setText = function (id, value) {
      var el = document.getElementById(id);
      if (el) { el.textContent = value; }
    };
    setText('kpiTotal', n(stats.total_all));
    setText('kpiToday', n(stats.total_today));
    setText('kpiAll', n(stats.total_all));
    setText('kpiReviewed', n(stats.reviewed_all));

    var categories = stats.categories || {};
    setText('kpiPolice', n((categories['Police Assistance'] || {}).all));
    setText('kpiMedical', n((categories['Medical Assistance'] || {}).all));
    setText('kpiFire', n((categories['Fire Assistance'] || {}).all));

    var methods = stats.methods || {};
    var camera = Number((methods.CAMERA || {}).all || 0);
    var sos = Number((methods.ONE_TOUCH_SOS || {}).all || 0);
    var methodTotal = camera + sos;
    setText('kpiCamera', n(camera));
    setText('kpiSos', n(sos));
    setText('kpiSosRatio', methodTotal ? Math.round((sos / methodTotal) * 100) + '%' : '0%');

    var camEl = document.getElementById('splitCamera');
    var sosEl = document.getElementById('splitSos');
    if (camEl) { camEl.style.width = (methodTotal ? (camera / methodTotal) * 100 : 50) + '%'; }
    if (sosEl) { sosEl.style.width = (methodTotal ? (sos / methodTotal) * 100 : 50) + '%'; }

    var gps = stats.gps || { valid: 0, unavailable: 0 };
    var gpsTotal = Number(gps.valid || 0) + Number(gps.unavailable || 0);
    setText('kpiGpsValid', n(gps.valid));
    setText('kpiGpsMissing', n(gps.unavailable));
    setText('kpiGpsRate', gpsTotal ? Math.round((Number(gps.valid || 0) / gpsTotal) * 100) + '%' : '0%');

    var gv = document.getElementById('splitGpsValid');
    var gm = document.getElementById('splitGpsMissing');
    if (gv) { gv.style.width = (gpsTotal ? (Number(gps.valid || 0) / gpsTotal) * 100 : 50) + '%'; }
    if (gm) { gm.style.width = (gpsTotal ? (Number(gps.unavailable || 0) / gpsTotal) * 100 : 50) + '%'; }

    var counts = document.getElementById('chipCounts');
    if (counts) {
      counts.textContent = 'Police ' + n((categories['Police Assistance'] || {}).all) +
        ' · Medical ' + n((categories['Medical Assistance'] || {}).all) +
        ' · Fire ' + n((categories['Fire Assistance'] || {}).all);
    }
  }

  /* ---------------- Category filter sync ---------------- */
  var CATEGORY_TOAST = {
    'Police Assistance': '#3B82F6',
    'Medical Assistance': '#10B981',
    'Fire Assistance': '#EF4444'
  };

  function currentCategory() {
    var select = document.getElementById('filterCategory');
    return select ? select.value : '';
  }

  function syncCategoryUi(category) {
    Array.prototype.forEach.call(document.querySelectorAll('.cat-chip'), function (chip) {
      chip.classList.toggle('is-active', (chip.getAttribute('data-category-filter') || '') === category);
    });
    Array.prototype.forEach.call(document.querySelectorAll('.kpi-cat-btn'), function (button) {
      button.classList.toggle('is-active', (button.getAttribute('data-category-filter') || '') === category);
    });
    var totalCard = document.querySelector('.kpi-clickable');
    if (totalCard) { totalCard.classList.toggle('is-active', category === ''); }
  }

  function setCategory(category) {
    var select = document.getElementById('filterCategory');
    if (select) { select.value = category; }
    syncCategoryUi(category);
    state.firstLoad = true;
    loadReports();
    if (category) {
      A.toast('Filtering by ' + category, 'The incident table and the Biñan City map now show only this category. Live polling keeps the filter applied.', { accent: CATEGORY_TOAST[category] || '#38BDF8', duration: 4000 });
    } else {
      A.toast('Showing all categories', 'The incident table and map are showing every assistance category again.', { accent: '#38BDF8', duration: 3000 });
    }
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-category-filter]'), function (node) {
    node.addEventListener('click', function () { setCategory(node.getAttribute('data-category-filter') || ''); });
    if (node.tagName !== 'BUTTON') {
      node.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          setCategory(node.getAttribute('data-category-filter') || '');
        }
      });
    }
  });

  function categoryBadge(category) {
    return '<span class="badge ' + (CATEGORY_BADGE[category] || 'badge-neutral') + '">' + esc(category.replace(' Assistance', '')) + '</span>';
  }

  function methodBadge(method) {
    if (method === 'ONE_TOUCH_SOS') {
      return '<span class="badge badge-sos">ONE-TOUCH SOS</span>';
    }
    return '<span class="badge badge-method">CAMERA</span>';
  }

  function gpsBadge(report) {
    if (report.gps_available === 1) {
      return '<span class="badge badge-ok">FIX</span>';
    }
    return '<span class="badge badge-warn">LOCATION UNAVAILABLE</span>';
  }

  function reportCoords(report) {
    if (report.gps_available !== 1 || report.latitude === null || report.longitude === null) {
      return '';
    }
    return Number(report.latitude).toFixed(6) + ', ' + Number(report.longitude).toFixed(6);
  }

  function reportAddress(report) {
    if (report.gps_available !== 1) {
      return '';
    }
    return report.location_address || report.location_label || '';
  }

  /** Bold specific address on the first line, monospace coordinates under it. */
  function locationCell(report) {
    if (report.gps_available !== 1) {
      return '<span class="badge badge-warn">LOCATION UNAVAILABLE</span>';
    }
    var address = reportAddress(report) || 'Specific address not resolved';
    var coords = reportCoords(report);
    return '<div class="loc-cell">' +
      '<span class="loc-address">' + esc(address) + '</span>' +
      '<span class="loc-coords mono">' + esc(coords) + '</span>' +
    '</div>';
  }

  function statusBadge(report) {
    return report.status === 'REVIEWED'
      ? '<span class="badge badge-reviewed">REVIEWED</span>'
      : '<span class="badge badge-neutral">CONFIRMED</span>';
  }

  function renderTable(reports) {
    var body = document.getElementById('reportTableBody');
    if (!body) { return; }

    if (!reports.length) {
      body.innerHTML = '<tr><td colspan="10" class="table-empty">No incident reports match the selected filters.</td></tr>';
      return;
    }

    body.innerHTML = reports.map(function (report) {
      return '<tr class="is-clickable" data-report-id="' + report.id + '">' +
        '<td><span class="report-id">' + esc(report.report_code) + '</span>' +
          (report.photo_count > 0 ? '<span class="text-xs muted mono" style="display:block">' + report.photo_count + ' img</span>' : '') + '</td>' +
        '<td>' + categoryBadge(report.category) + '</td>' +
        '<td>' + methodBadge(report.reporting_method) + '</td>' +
        '<td>' + locationCell(report) + '</td>' +
        '<td><span class="badge ' + (report.time_source === 'GNSS' ? 'badge-gnss' : 'badge-rtc') + '">' + esc(report.time_source) + '</span></td>' +
        '<td class="mono text-sm">' + esc(report.device_code) + '</td>' +
        '<td class="mono text-sm nowrap">' + esc(fmt(report.device_created_at, false)) + '</td>' +
        '<td class="mono text-sm nowrap">' + esc(fmt(report.server_received_at, false)) + '</td>' +
        '<td class="mono text-sm">' + report.photo_count + '</td>' +
        '<td>' + statusBadge(report) + '</td>' +
      '</tr>';
    }).join('');

    Array.prototype.forEach.call(body.querySelectorAll('tr[data-report-id]'), function (row) {
      row.addEventListener('click', function () {
        var id = Number(row.getAttribute('data-report-id'));
        var report = state.reports.find(function (r) { return r.id === id; });
        if (report) {
          openDrawer(report);
          focusReportOnMap(report);
        }
      });
    });
  }

  function renderFeed(reports) {
    var feed = document.getElementById('liveFeed');
    if (!feed) { return; }
    if (!reports.length) {
      feed.innerHTML = '<div class="feed-item"><div class="feed-main muted text-sm">No reports received yet. Open the Virtual AGAPAY Device and transmit a demo report.</div></div>';
      return;
    }
    feed.innerHTML = reports.slice(0, 8).map(function (report) {
      var color = CATEGORY_COLORS[report.category] || '#38BDF8';
      return '<div class="feed-item" data-report-id="' + report.id + '" style="cursor:pointer">' +
        '<span class="feed-dot" style="background:' + color + '"></span>' +
        '<div class="feed-main">' +
          '<div class="feed-title">' + esc(report.category) + ' ' + methodBadge(report.reporting_method) + '</div>' +
          '<div class="feed-meta"><span class="mono">' + esc(report.report_code) + '</span><span>' + esc(report.device_code) + '</span>' +
          (report.gps_available === 1 ? '' : '<span style="color:#FCD34D">Location Unavailable</span>') + '</div>' +
        '</div>' +
        '<span class="feed-time">' + esc(A.timeAgo(report.server_received_at)) + '</span>' +
      '</div>';
    }).join('');

    Array.prototype.forEach.call(feed.querySelectorAll('[data-report-id]'), function (row) {
      row.addEventListener('click', function () {
        var id = Number(row.getAttribute('data-report-id'));
        var report = state.reports.find(function (r) { return r.id === id; });
        if (report) { openDrawer(report); focusReportOnMap(report); }
      });
    });
  }

  function updateTableSummary(reports, count) {
    var el = document.getElementById('tableSummary');
    if (el) {
      el.textContent = count + ' report' + (count === 1 ? '' : 's') + ' shown · newest first · server time ' + fmt(new Date(), false);
    }
    var badge = document.getElementById('tableCount');
    if (badge) { badge.textContent = count + ' records'; }
  }

  /* ---------------- Drawer ---------------- */
  var drawer = document.getElementById('reportDrawer');
  var backdrop = document.getElementById('drawerBackdrop');

  function detailCell(label, value, options) {
    options = options || {};
    return '<div class="detail-cell' + (options.span ? ' span-2' : '') + '">' +
      '<div class="detail-label">' + esc(label) + '</div>' +
      '<div class="detail-value' + (options.mono ? ' mono' : '') + '">' + value + '</div>' +
    '</div>';
  }

  function openDrawer(report) {
    state.activeReport = report;
    if (!drawer) { return; }

    document.getElementById('drawerCode').textContent = report.report_code;
    document.getElementById('drawerTitle').textContent = report.category;
    document.getElementById('drawerSub').textContent =
      report.device_code + ' · received ' + fmt(report.server_received_at);

    var badges = document.getElementById('drawerBadges');
    badges.innerHTML =
      '<span class="badge ' + (CATEGORY_BADGE[report.category] || 'badge-neutral') + '">' + esc(report.category) + '</span>' +
      methodBadge(report.reporting_method) +
      (report.gps_available === 1
        ? '<span class="badge badge-ok">VALID GNSS FIX</span>'
        : '<span class="badge badge-warn">LOCATION UNAVAILABLE</span>') +
      '<span class="badge ' + (report.time_source === 'GNSS' ? 'badge-gnss' : 'badge-rtc') + '">' + esc(report.time_source) + ' TIME</span>' +
      (report.status === 'REVIEWED'
        ? '<span class="badge badge-reviewed">REVIEWED</span>'
        : '<span class="badge badge-neutral">CONFIRMED RECEIVED</span>');

    var coords = reportCoords(report);
    var coordsHtml;
    if (coords) {
      coordsHtml = '<div class="copy-row"><span class="mono">' + esc(coords) + '</span>' +
        '<button type="button" class="copy-btn" data-copy="' + esc(coords) + '">copy</button></div>';
    } else {
      coordsHtml = '<span class="badge badge-warn">Location Unavailable</span>';
    }
    var addressHtml = report.gps_available === 1
      ? '<strong class="loc-address-lg">' + esc(reportAddress(report) || 'Specific address not resolved') + '</strong>'
      : '<span class="badge badge-warn">Location Unavailable</span>';

    var mapLink = '';
    if (report.gps_available === 1) {
      mapLink = '<a href="https://www.google.com/maps?q=' + encodeURIComponent(report.latitude + ',' + report.longitude) +
        '" target="_blank" rel="noopener noreferrer">Open in Google Maps ↗</a>';
    }

    var grid = document.getElementById('drawerGrid');
    grid.innerHTML = [
      detailCell('Report ID', '<span class="report-id">' + esc(report.report_code) + '</span>', { mono: false }),
      detailCell('Device Code', esc(report.device_code), { mono: true }),
      detailCell('Specific Location', addressHtml, { span: true }),
      detailCell('GPS Coordinates', coordsHtml, { span: true }),
      detailCell('GNSS Accuracy', report.gps_accuracy_m ? esc(report.gps_accuracy_m) + ' m · ' + esc(report.gps_satellites || 0) + ' sat' : '—'),
      detailCell('Location Reference', report.location_label ? esc(report.location_label) : '—'),
      detailCell('Device Created Time', esc(fmt(report.device_created_at)) + '<br><span class="text-xs muted">' + esc(report.time_source === 'GNSS' ? 'Source: NEO-M8N GNSS' : 'Source: DS3231 RTC backup') + '</span>'),
      detailCell('Server Received Time', esc(fmt(report.server_received_at))),
      detailCell('Delivery Latency', esc(report.latency_ms) + ' ms'),
      detailCell('Processing Time', esc(report.processing_ms) + ' ms'),
      detailCell('Payload Size', (Number(report.payload_bytes) / 1024).toFixed(1) + ' KB'),
      detailCell('Battery Level', report.battery_percent !== null ? esc(report.battery_percent) + '%' : '—'),
      detailCell('Cellular Link', (report.sim_carrier || report.cellular_network)
        ? esc(report.sim_carrier || report.cellular_network) +
          (report.network_type ? ' · ' + esc(report.network_type) : '') +
          (report.signal_strength_dbm !== null ? ' · ' + esc(report.signal_strength_dbm) + ' dBm' : '')
        : '—', { span: true }),
      detailCell('Photos Attached', esc(report.photo_count) + (report.photos && report.photos.length ? '' : ' (no photo evidence)')),
      detailCell('Review Status', report.status === 'REVIEWED' ? '<span class="badge badge-reviewed">REVIEWED (manual)</span>' : '<span class="badge badge-neutral">CONFIRMED RECEIVED</span>'),
      report.status === 'REVIEWED'
        ? detailCell('Reviewed By', esc(report.reviewer_name || 'Command Center') + '<br><span class="text-xs muted">' + esc(fmt(report.reviewed_at)) + '</span>', { span: true })
        : '',
      report.review_note ? detailCell('Human Monitoring Note', esc(report.review_note), { span: true }) : '',
      mapLink ? detailCell('Map', mapLink, { span: true }) : ''
    ].join('');

    var photos = document.getElementById('drawerPhotos');
    document.getElementById('drawerPhotoCount').textContent = (report.photos || []).length + ' photo(s)';
    if (report.photos && report.photos.length) {
      photos.innerHTML = report.photos.map(function (photo, index) {
        return '<figure class="photo-thumb" data-src="' + esc(photo.url) + '" data-caption="' + esc(report.report_code + ' · photo ' + (index + 1)) + '" style="margin:0">' +
          '<img src="' + esc(photo.url) + '" alt="Incident photo ' + (index + 1) + ' for ' + esc(report.report_code) + '" loading="lazy">' +
          '<span>' + (index + 1) + '/' + report.photos.length + '</span>' +
        '</figure>';
      }).join('');
      Array.prototype.forEach.call(photos.querySelectorAll('.photo-thumb'), function (thumb) {
        thumb.addEventListener('click', function () {
          openLightbox(thumb.getAttribute('data-src'), thumb.getAttribute('data-caption'));
        });
      });
    } else {
      photos.innerHTML = '<div class="no-photos">No photo evidence attached. This report was transmitted using One-Touch SOS without captured photographs, or via Camera without a stored frame.</div>';
    }

    var copyBtn = grid.querySelector('[data-copy]');
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        A.copyText(copyBtn.getAttribute('data-copy'), copyBtn);
      });
    }

    var reviewForm = document.getElementById('reviewForm');
    reviewForm.setAttribute('data-report-id', String(report.id));
    document.getElementById('reviewNote').value = report.review_note || '';
    var clearBtn = document.getElementById('clearReview');
    clearBtn.style.display = report.status === 'REVIEWED' ? '' : 'none';

    document.getElementById('drawerFooterMeta').textContent = report.device_code + ' · ' + report.time_source + ' · ' + report.photo_count + ' photo(s)';

    drawer.classList.add('is-open');
    drawer.setAttribute('aria-hidden', 'false');
    backdrop.classList.add('is-open');
    document.body.style.overflow = 'hidden';
  }

  function closeDrawer() {
    if (!drawer) { return; }
    drawer.classList.remove('is-open');
    drawer.setAttribute('aria-hidden', 'true');
    backdrop.classList.remove('is-open');
    document.body.style.overflow = '';
  }

  document.getElementById('drawerClose').addEventListener('click', closeDrawer);
  document.getElementById('drawerClose2').addEventListener('click', closeDrawer);
  backdrop.addEventListener('click', closeDrawer);
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      closeDrawer();
      closeLightbox();
    }
  });

  /* ---------------- Review ---------------- */
  var reviewForm = document.getElementById('reviewForm');
  reviewForm.addEventListener('submit', function (event) {
    event.preventDefault();
    submitReview('REVIEWED');
  });
  document.getElementById('clearReview').addEventListener('click', function () {
    submitReview('CONFIRMED_RECEIVED');
  });

  async function submitReview(status) {
    var reportId = Number(reviewForm.getAttribute('data-report-id') || 0);
    var note = document.getElementById('reviewNote').value.trim();
    if (!reportId) { return; }
    if (status === 'REVIEWED' && note.length < 3) {
      A.toast('Note required', 'Add a short human monitoring note before marking this report reviewed.', { accent: '#F59E0B' });
      return;
    }
    try {
      var response = await fetch('./api/review_report.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
          'Accept': 'application/json'
        },
        body: JSON.stringify({ report_id: reportId, status: status, review_note: note })
      });
      var data = await response.json();
      if (!response.ok || !data.ok) { throw new Error(data.message || 'Review failed'); }
      A.toast('Review saved', data.message, { accent: '#10B981' });
      closeDrawer();
      loadReports();
    } catch (error) {
      A.toast('Could not save review', error.message, { accent: '#EF4444' });
    }
  }

  /* ---------------- Lightbox ---------------- */
  var lightbox = document.getElementById('lightbox');
  function openLightbox(src, caption) {
    if (!lightbox) { return; }
    document.getElementById('lightboxImg').src = src;
    document.getElementById('lightboxCap').textContent = caption || '';
    lightbox.classList.add('is-open');
  }
  function closeLightbox() {
    if (!lightbox) { return; }
    lightbox.classList.remove('is-open');
    document.getElementById('lightboxImg').src = '';
  }
  document.getElementById('lightboxClose').addEventListener('click', closeLightbox);
  lightbox.addEventListener('click', function (event) {
    if (event.target === lightbox) { closeLightbox(); }
  });

  /* ---------------- Filters ---------------- */
  var filterForm = document.getElementById('filterForm');
  var debounceTimer = null;

  function applyFilters() {
    state.firstLoad = true;
    loadReports();
  }

  Array.prototype.forEach.call(filterForm.querySelectorAll('select, input[type="date"]'), function (input) {
    input.addEventListener('change', applyFilters);
  });
  document.getElementById('filterQ').addEventListener('input', function () {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(applyFilters, 320);
  });
  var categorySelect = document.getElementById('filterCategory');
  if (categorySelect) {
    categorySelect.addEventListener('change', function () { syncCategoryUi(categorySelect.value); });
  }
  document.getElementById('filterReset').addEventListener('click', function () {
    filterForm.reset();
    syncCategoryUi('');
    applyFilters();
  });
  document.getElementById('refreshNow').addEventListener('click', function () {
    loadReports();
    A.toast('Feed refreshed', 'Pulled the latest confirmed reports from the API.', { accent: '#38BDF8', duration: 3000 });
  });

  /* ---------------- SIM & cellular network panel ---------------- */
  function signalMeter(bars) {
    var html = '<span class="signal-meter" aria-hidden="true">';
    for (var i = 1; i <= 4; i++) {
      html += '<span class="signal-bar' + (i <= bars ? ' on' : '') + '" style="height:' + (4 + i * 3) + 'px"></span>';
    }
    return html + '</span>';
  }

  function simBadgeClass(status) {
    if (status === 'ACTIVE') { return 'badge-ok'; }
    if (status === 'NO_SIM' || status === 'SIM_ERROR') { return 'badge-warn'; }
    return 'badge-neutral';
  }

  function networkBadgeClass(status) {
    if (status === 'CONNECTED') { return 'badge-ok'; }
    return 'badge-warn';
  }

  function renderSimPanel(devices) {
    var grid = document.getElementById('simGrid');
    var badge = document.getElementById('simPanelState');
    if (!grid) { return; }

    if (!devices || !devices.length) {
      grid.innerHTML = '<div class="sim-empty">No carabiner units registered. Add a unit in Carabiner Units.</div>';
      if (badge) { badge.textContent = 'NO UNITS'; }
      return;
    }

    var totalUsage = 0;
    grid.innerHTML = devices.map(function (device) {
      totalUsage += Number(device.data_usage_bytes || 0);
      var simBadge = '<span class="badge ' + simBadgeClass(device.sim_status) + '">' + esc(device.sim_status_label) + '</span>';
      var netBadge = '<span class="badge ' + networkBadgeClass(device.network_status) + '">' + esc(device.network_status_label) + '</span>';
      var percent = Math.max(0, Math.min(100, Number(device.data_usage_percent || 0)));
      var fillClass = percent >= 90 ? ' is-critical' : (percent >= 70 ? ' is-warn' : '');

      return '<article class="sim-card' + (device.active ? '' : ' is-inactive') + '">' +
        '<div class="sim-card-head">' +
          '<div>' +
            '<strong class="mono">' + esc(device.code) + '</strong>' +
            '<span class="text-xs muted">' + esc(device.label) + '</span>' +
          '</div>' +
          '<span class="badge ' + (device.active ? 'badge-accent' : 'badge-neutral') + '">' + (device.active ? 'ONLINE UNIT' : 'INACTIVE') + '</span>' +
        '</div>' +
        '<div class="sim-rows">' +
          '<div class="sim-row"><span class="sim-label">SIM Card</span>' +
            '<span class="sim-value">' + simBadge +
              (device.sim_number ? '<span class="mono text-xs">' + esc(device.sim_number) + '</span>' : '') +
            '</span></div>' +
          '<div class="sim-row"><span class="sim-label">Carrier</span>' +
            '<span class="sim-value"><strong>' + esc(device.sim_carrier) + '</strong>' +
              '<span class="text-xs muted">' + esc(device.network_type) + '</span></span></div>' +
          '<div class="sim-row"><span class="sim-label">Network</span>' +
            '<span class="sim-value">' + netBadge + signalMeter(Number(device.signal_bars || 0)) +
              '<span class="mono text-xs">' + esc(device.signal_strength_dbm) + ' dBm</span>' +
            '</span></div>' +
          '<div class="sim-row"><span class="sim-label">Mobile Data</span>' +
            '<span class="sim-value mono">' + esc(device.data_usage_human) + ' / ' + esc(device.data_allowance_mb) + ' MB</span></div>' +
        '</div>' +
        '<div class="data-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + percent + '" aria-label="Mobile data used">' +
          '<div class="data-fill' + fillClass + '" style="width:' + percent + '%"></div>' +
        '</div>' +
        '<div class="sim-foot">' +
          '<span>' + percent + '% of allowance</span>' +
          '<span class="mono">' + esc(device.report_count) + ' report(s) transmitted</span>' +
        '</div>' +
      '</article>';
    }).join('');

    if (badge) {
      badge.textContent = devices.length + ' UNITS · ' + formatBytes(totalUsage);
    }
  }

  function formatBytes(bytes) {
    bytes = Number(bytes || 0);
    if (bytes <= 0) { return '0 KB'; }
    if (bytes < 1024) { return bytes + ' B'; }
    if (bytes < 1048576) { return (bytes / 1024).toFixed(1) + ' KB'; }
    return (bytes / 1048576).toFixed(2) + ' MB';
  }

  async function loadDeviceStatus() {
    try {
      var response = await fetch('./api/device_status.php', {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      if (!response.ok) { return; }
      var data = await response.json();
      if (data.ok) { renderSimPanel(data.devices); }
    } catch (error) {
      var badge = document.getElementById('simPanelState');
      if (badge) { badge.textContent = 'TELEMETRY RETRY'; }
    }
  }

  /* ---------------- Boot ---------------- */
  updateSyncState();
  syncCategoryUi(currentCategory());
  initMap();
  loadReports();
  loadDeviceStatus();
  setInterval(loadDeviceStatus, 5000);
  schedulePolling();
})();
