<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

$pageTitle    = 'Monitoring Dashboard';
$pageSubtitle = 'Live incident reports transmitted by AGAPAY carabiner units across Biñan City.';
$activeNav    = 'dashboard';
$useToastStack = true;
$pageScripts  = ['./assets/js/dashboard.js'];
$pageStyles   = ['https://unpkg.com/leaflet@1.9.4/dist/leaflet.css'];

$pageActions = '<a class="btn btn-ghost btn-sm" href="./analytics.php">Evaluation Analytics</a>';
if ($AGAPAY_USER['role'] === 'admin') {
    $pageActions = '<a class="btn btn-primary btn-sm" href="./device_demo.php">Open Virtual AGAPAY Device</a>' . $pageActions;
}
$pageActions .= '<button class="btn btn-ghost btn-sm" type="button" id="refreshNow">Refresh</button>';

require __DIR__ . '/includes/header.php';
?>
<section class="kpi-grid" aria-label="Monitoring summary">
  <article class="kpi kpi-clickable" data-category-filter="" role="button" tabindex="0" title="Show all categories">
    <p class="kpi-label">Total Confirmed Reports <span class="kpi-filter-hint">all categories</span></p>
    <div class="kpi-value" id="kpiTotal">—<small>reports</small></div>
    <div class="kpi-foot">
      <span>Today <b id="kpiToday">—</b></span>
      <span>All-time <b id="kpiAll">—</b></span>
      <span>Reviewed <b id="kpiReviewed">—</b></span>
    </div>
  </article>

  <article class="kpi kpi-police kpi-categories">
    <p class="kpi-label">Assistance Categories <span class="kpi-filter-hint">click to filter</span></p>
    <div class="kpi-lines">
      <button type="button" class="kpi-line kpi-cat-btn cat-btn-police" data-category-filter="Police Assistance">
        <span class="badge-dot" style="background:#3B82F6"></span> Police <b id="kpiPolice">—</b>
      </button>
      <button type="button" class="kpi-line kpi-cat-btn cat-btn-medical" data-category-filter="Medical Assistance">
        <span class="badge-dot" style="background:#10B981"></span> Medical <b id="kpiMedical">—</b>
      </button>
      <button type="button" class="kpi-line kpi-cat-btn cat-btn-fire" data-category-filter="Fire Assistance">
        <span class="badge-dot" style="background:#EF4444"></span> Fire <b id="kpiFire">—</b>
      </button>
    </div>
    <div class="kpi-foot"><span>Fixed three-category taxonomy</span></div>
  </article>

  <article class="kpi kpi-medical">
    <p class="kpi-label">Reporting Method</p>
    <div class="kpi-value" id="kpiSosRatio">—<small>SOS share</small></div>
    <div class="kpi-foot">
      <span>CAMERA <b id="kpiCamera">—</b></span>
      <span>ONE_TOUCH_SOS <b id="kpiSos">—</b></span>
    </div>
    <div class="kpi-split" aria-hidden="true">
      <span id="splitCamera" style="width:50%;background:#38BDF8"></span>
      <span id="splitSos" style="width:50%;background:#F97316"></span>
    </div>
  </article>

  <article class="kpi kpi-fire">
    <p class="kpi-label">GPS Fix Rate</p>
    <div class="kpi-value" id="kpiGpsRate">—<small>valid fix</small></div>
    <div class="kpi-foot">
      <span>Valid Fix <b id="kpiGpsValid">—</b></span>
      <span>Unavailable <b id="kpiGpsMissing">—</b></span>
    </div>
    <div class="kpi-split" aria-hidden="true">
      <span id="splitGpsValid" style="width:50%;background:#22C55E"></span>
      <span id="splitGpsMissing" style="width:50%;background:#F59E0B"></span>
    </div>
  </article>
</section>

<section class="dash-split">
  <article class="card map-card">
    <div class="card-head">
      <div>
        <h2>Live Incident Map · Biñan City, Laguna</h2>
        <p class="card-sub">Markers reflect reports with a valid GNSS fix. Reports without a fix are listed as “Location Unavailable”.</p>
      </div>
      <span class="badge badge-accent mono" id="mapMarkerCount">— markers</span>
    </div>
    <div class="card-body flush">
      <div class="map-shell">
        <div id="map" role="application" aria-label="Biñan City incident map"></div>
        <div class="map-fallback" id="mapFallback">
          <svg class="map-fallback-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M9 20 3 17V4l6 3 6-3 6 3v13l-6-3-6 3Z"/><path d="M9 7v13M15 4v13"/></svg>
          <strong>Map tiles are unavailable</strong>
          <span class="text-sm" style="max-width:46ch">The dashboard is running in offline fallback mode. All incident records, coordinates, and analytics remain fully functional — reconnect to the internet to restore OpenStreetMap tiles.</span>
        </div>
      </div>
      <div class="category-chips" id="mapCategoryChips" role="group" aria-label="Filter map and table by category">
        <button type="button" class="cat-chip is-active" data-category-filter="">All Assistance</button>
        <button type="button" class="cat-chip chip-police" data-category-filter="Police Assistance">Police</button>
        <button type="button" class="cat-chip chip-medical" data-category-filter="Medical Assistance">Medical</button>
        <button type="button" class="cat-chip chip-fire" data-category-filter="Fire Assistance">Fire</button>
        <span class="cat-chip-counts mono" id="chipCounts">—</span>
      </div>
      <div class="map-legend">
        <span class="legend-item"><span class="legend-swatch" style="background:#3B82F6"></span> Police Assistance</span>
        <span class="legend-item"><span class="legend-swatch" style="background:#10B981"></span> Medical Assistance</span>
        <span class="legend-item"><span class="legend-swatch" style="background:#EF4444"></span> Fire Assistance</span>
        <span class="legend-item" style="margin-left:auto"><span class="mono" id="mapCenterLabel">14.3422° N, 121.0807° E</span></span>
      </div>
    </div>
  </article>

  <article class="card">
    <div class="card-head">
      <div>
        <h2>Live Feed</h2>
        <p class="card-sub">Auto-refreshes every 3 seconds while Live Sync is on.</p>
      </div>
      <span class="badge badge-accent" id="syncState"><span class="badge-dot" style="background:#38BDF8"></span> Syncing</span>
    </div>
    <div class="feed" id="liveFeed">
      <div class="feed-item"><div class="feed-main muted text-sm">Loading incident feed…</div></div>
    </div>
  </article>
</section>

<section class="card sim-panel" aria-label="SIM card, cellular network and mobile data status">
  <div class="card-head">
    <div>
      <h2>SIM &amp; Cellular Network Status</h2>
      <p class="card-sub">SIMCom A7670SA LTE telemetry for each AGAPAY carabiner unit — SIM state, carrier, signal strength and accumulated mobile data usage.</p>
    </div>
    <span class="badge badge-accent mono" id="simPanelState">SYNCING</span>
  </div>
  <div class="card-body">
    <div class="sim-grid" id="simGrid">
      <div class="sim-empty">Loading SIM and cellular telemetry…</div>
    </div>
  </div>
</section>

<section class="card">
  <div class="card-head">
    <div>
      <h2>Incident Reports</h2>
      <p class="card-sub" id="tableSummary">Confirmed reports received from authorized AGAPAY carabiner units.</p>
    </div>
    <span class="badge badge-neutral mono" id="tableCount">—</span>
  </div>

  <div class="category-chips" id="tableCategoryChips" role="group" aria-label="Filter incident table by category">
    <button type="button" class="cat-chip is-active" data-category-filter="">All</button>
    <button type="button" class="cat-chip chip-police" data-category-filter="Police Assistance">Police Assistance</button>
    <button type="button" class="cat-chip chip-medical" data-category-filter="Medical Assistance">Medical Assistance</button>
    <button type="button" class="cat-chip chip-fire" data-category-filter="Fire Assistance">Fire Assistance</button>
  </div>

  <form class="filter-bar" id="filterForm" autocomplete="off">
    <label class="field search">
      <span class="field-label">Search</span>
      <input type="search" name="q" id="filterQ" placeholder="Report ID, device code, location">
    </label>
    <label class="field">
      <span class="field-label">Category</span>
      <select name="category" id="filterCategory">
        <option value="">All categories</option>
        <option>Police Assistance</option>
        <option>Medical Assistance</option>
        <option>Fire Assistance</option>
      </select>
    </label>
    <label class="field">
      <span class="field-label">Method</span>
      <select name="method" id="filterMethod">
        <option value="">All methods</option>
        <option value="CAMERA">CAMERA</option>
        <option value="ONE_TOUCH_SOS">ONE_TOUCH_SOS</option>
      </select>
    </label>
    <label class="field">
      <span class="field-label">GPS Status</span>
      <select name="gps" id="filterGps">
        <option value="">All</option>
        <option value="valid">Valid Fix</option>
        <option value="unavailable">Location Unavailable</option>
      </select>
    </label>
    <label class="field">
      <span class="field-label">Time Source</span>
      <select name="time_source" id="filterTimeSource">
        <option value="">All</option>
        <option value="GNSS">GNSS (NEO-M8N)</option>
        <option value="RTC">RTC (DS3231)</option>
      </select>
    </label>
    <label class="field">
      <span class="field-label">From</span>
      <input type="date" name="date_from" id="filterFrom">
    </label>
    <label class="field">
      <span class="field-label">To</span>
      <input type="date" name="date_to" id="filterTo">
    </label>
    <button class="btn btn-ghost btn-sm" type="button" id="filterReset">Reset</button>
  </form>

  <div class="table-wrap">
    <table class="data" id="reportTable">
      <thead>
        <tr>
          <th>Report ID</th>
          <th>Category</th>
          <th>Method</th>
          <th>Specific Location</th>
          <th>Time Source</th>
          <th>Device</th>
          <th>Device Time</th>
          <th>Received</th>
          <th>Photos</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody id="reportTableBody">
        <tr><td colspan="10" class="table-empty">Loading incident reports…</td></tr>
      </tbody>
    </table>
  </div>
</section>

<div class="backdrop" id="drawerBackdrop"></div>
<aside class="drawer" id="reportDrawer" aria-hidden="true" aria-labelledby="drawerTitle" role="dialog" aria-modal="true">
  <div class="drawer-head">
    <div style="min-width:0">
      <span class="eyebrow" id="drawerCode">REPORT</span>
      <h2 id="drawerTitle">Incident Report</h2>
      <p class="drawer-sub" id="drawerSub">—</p>
    </div>
    <button class="icon-btn" type="button" id="drawerClose" aria-label="Close report details">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>
    </button>
  </div>
  <div class="drawer-body" id="drawerBody">
    <div class="detail-hero" id="drawerBadges"></div>
    <div class="detail-grid" id="drawerGrid"></div>
    <section>
      <div class="card-head" style="padding:0 0 10px;border:0">
        <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.1em;color:var(--muted)">Photo Evidence</h3>
        <span class="badge badge-neutral" id="drawerPhotoCount">0</span>
      </div>
      <div class="photo-grid" id="drawerPhotos"></div>
    </section>
    <section>
      <div class="card-head" style="padding:0 0 10px;border:0">
        <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.1em;color:var(--muted)">Manual Command Center Review</h3>
      </div>
      <form id="reviewForm" data-report-id="">
        <label class="field">
          <span class="field-label">Human monitoring note</span>
          <textarea id="reviewNote" maxlength="2000" placeholder="e.g. Verified through field unit radio. Forwarded to duty desk for manual assessment."></textarea>
        </label>
        <p class="text-xs muted mt-8">
          This action records a human review only. AGAPAY does not perform automated classification,
          severity scoring, prioritization, or responder dispatch.
        </p>
        <div class="form-actions" style="justify-content:flex-start">
          <button class="btn btn-primary btn-sm" type="submit" name="status" value="REVIEWED">Save as Reviewed</button>
          <button class="btn btn-ghost btn-sm" type="button" id="clearReview">Clear Review</button>
        </div>
      </form>
    </section>
  </div>
  <div class="drawer-foot">
    <span class="text-xs muted mono" id="drawerFooterMeta"></span>
    <button class="btn btn-ghost btn-sm" type="button" id="drawerClose2">Close</button>
  </div>
</aside>

<div class="lightbox" id="lightbox" role="dialog" aria-modal="true" aria-label="Incident photo">
  <button class="icon-btn lightbox-close" type="button" id="lightboxClose" aria-label="Close photo">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>
  </button>
  <img id="lightboxImg" alt="Incident photograph">
  <p class="lightbox-cap" id="lightboxCap"></p>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
