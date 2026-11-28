<?php
declare(strict_types=1);

/**
 * AGAPAY — shared page head, sidebar and topbar.
 * Expects: $pageTitle, optional $pageSubtitle, $activeNav, $pageActions (HTML).
 */

if (!defined('AGAPAY_APP_NAME')) {
    http_response_code(500);
    exit('AGAPAY bootstrap missing.');
}

$AGAPAY_USER = current_user();
if ($AGAPAY_USER === null) {
    redirect('./login.php');
}

$pageTitle     = $pageTitle ?? 'Command Center';
$pageSubtitle  = $pageSubtitle ?? '';
$activeNav     = $activeNav ?? 'dashboard';
$pageActions   = $pageActions ?? '';
$isAdmin       = $AGAPAY_USER['role'] === 'admin';
$initials      = strtoupper(substr($AGAPAY_USER['full_name'], 0, 1) . (str_contains($AGAPAY_USER['full_name'], ' ') ? substr(strrchr($AGAPAY_USER['full_name'], ' '), 1, 1) : ''));
$flashes       = flash_all();

$navItems = [
    ['id' => 'dashboard',  'label' => 'Monitoring Dashboard', 'href' => './dashboard.php', 'icon' => 'grid', 'roles' => ['admin', 'command_center']],
    ['id' => 'device',     'label' => 'Virtual AGAPAY Device', 'href' => './device_demo.php', 'icon' => 'chip', 'roles' => ['admin'], 'tag' => 'Demo'],
    ['id' => 'analytics',  'label' => 'Evaluation Analytics', 'href' => './analytics.php', 'icon' => 'chart', 'roles' => ['admin', 'command_center']],
];
$adminItems = [
    ['id' => 'users',      'label' => 'Personnel Accounts', 'href' => './users.php', 'icon' => 'users'],
    ['id' => 'devices',    'label' => 'Carabiner Units', 'href' => './devices.php', 'icon' => 'device'],
    ['id' => 'audit',      'label' => 'Audit Logs', 'href' => './audit_logs.php', 'icon' => 'shield'],
];

$icons = [
    'grid'   => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
    'chip'   => '<rect x="6" y="6" width="12" height="12" rx="2"/><path d="M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3"/>',
    'chart'  => '<path d="M3 21h18M6 17V9M11 17V5M16 17v-6M21 17v-9"/>',
    'users'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13A4 4 0 0 1 16 11"/>',
    'device' => '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 6h2M11 10h2M11 14h2"/>',
    'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/>',
    'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · AGAPAY Command Center</title>
<meta name="robots" content="noindex, nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="./assets/css/app.css">
<?php if (!empty($pageStyles)): foreach ((array) $pageStyles as $style): ?>
<link rel="stylesheet" href="<?= e($style) ?>">
<?php endforeach; endif; ?>
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<script>
  (function () {
    try {
      var saved = localStorage.getItem('agapay.theme');
      if (saved === 'light' || saved === 'dark') { document.documentElement.setAttribute('data-theme', saved); }
      if (localStorage.getItem('agapay.sidebar') === 'collapsed') { document.body.classList.add('sidebar-collapsed'); }
    } catch (e) {}
  })();
</script>
</head>
<body class="app-body" data-page="<?= e($activeNav) ?>">
<a class="skip-link" href="#mainContent">Skip to content</a>
<div class="app-shell">
  <aside class="sidebar" id="sidebar">
    <a class="sidebar-brand" href="./dashboard.php">
      <span class="brand-mark">AG</span>
      <span class="brand-text">
        <strong>AGAPAY</strong>
        <small>Biñan CDRRMO</small>
      </span>
    </a>

    <nav class="sidebar-nav" aria-label="Primary">
      <p class="nav-label">Operations</p>
      <?php foreach ($navItems as $item): ?>
        <?php if (!in_array($AGAPAY_USER['role'], $item['roles'], true)) { continue; } ?>
        <a class="nav-link <?= $activeNav === $item['id'] ? 'active' : '' ?>" href="<?= e($item['href']) ?>" title="<?= e($item['label']) ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $icons[$item['icon']] ?></svg>
          <span class="nav-text"><?= e($item['label']) ?></span>
          <?php if (!empty($item['tag'])): ?><span class="nav-tag"><?= e($item['tag']) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>

      <?php if ($isAdmin): ?>
        <p class="nav-label">Administration</p>
        <?php foreach ($adminItems as $item): ?>
          <a class="nav-link <?= $activeNav === $item['id'] ? 'active' : '' ?>" href="<?= e($item['href']) ?>" title="<?= e($item['label']) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $icons[$item['icon']] ?></svg>
            <span class="nav-text"><?= e($item['label']) ?></span>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>

      <p class="nav-label">Account</p>
      <a class="nav-link <?= $activeNav === 'profile' ? 'active' : '' ?>" href="./profile.php" title="My Profile">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $icons['user'] ?></svg>
        <span class="nav-text">My Profile</span>
      </a>
    </nav>

    <div class="sidebar-foot">
      <div class="mono" style="color:var(--accent)">AGAPAY v1.0</div>
      ESP32-S3 · NEO-M8N · A7670SA<br>
      Command Center Portal
    </div>
  </aside>

  <div class="app-main">
    <header class="topbar">
      <button class="icon-btn" id="sidebarToggle" title="Toggle sidebar" aria-label="Toggle sidebar">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
      </button>

      <div class="topbar-status">
        <span class="status-pill"><span class="pulse-dot"></span> SYSTEM ONLINE</span>
        <span class="topbar-clock mono"><span id="phtClock">--:--:--</span><small id="phtDate">PHT</small></span>
      </div>

      <div class="topbar-actions">
        <label class="switch" title="Auto-refresh the live incident feed">
          <input type="checkbox" id="liveSyncToggle" checked>
          <span class="track"></span>
          <span>Live Sync</span>
        </label>
        <button class="icon-btn" id="chimeToggle" title="Toggle notification chime" aria-label="Toggle notification chime" aria-pressed="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5a5 5 0 0 1 5 5v3l2 3H4l2-3v-3a5 5 0 0 1 5-5Z"/><path d="M9 19a3 3 0 0 0 6 0"/></svg>
        </button>
        <button class="icon-btn" id="themeToggle" title="Switch theme" aria-label="Switch color theme">
          <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5 19 19M19 5l-1.5 1.5M6.5 17.5 5 19"/></svg>
          <svg class="icon-moon hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M21 12.8A8.5 8.5 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z"/></svg>
        </button>
        <div class="user-chip" title="<?= e($AGAPAY_USER['full_name']) ?>">
          <span class="avatar"><?= e($initials) ?></span>
          <div>
            <strong><?= e($AGAPAY_USER['full_name']) ?></strong>
            <small><?= $isAdmin ? 'Administrator' : 'Command Center' ?></small>
          </div>
        </div>
        <a class="btn btn-ghost btn-sm" href="./logout.php">Sign Out</a>
      </div>
    </header>

    <main class="page" id="mainContent">
      <div class="page-head">
        <div>
          <span class="eyebrow">Biñan City CDRRMO · Emergency Incident Monitoring</span>
          <h1><?= e($pageTitle) ?></h1>
          <?php if ($pageSubtitle !== ''): ?><p class="page-sub"><?= e($pageSubtitle) ?></p><?php endif; ?>
        </div>
        <?php if ($pageActions !== ''): ?>
          <div class="page-head-actions"><?= $pageActions ?></div>
        <?php endif; ?>
      </div>

      <?php foreach ($flashes as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>" role="status"><?= e($flash['message']) ?></div>
      <?php endforeach; ?>
