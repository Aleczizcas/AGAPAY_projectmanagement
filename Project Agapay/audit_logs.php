<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

if ($AGAPAY_USER['role'] !== 'admin') {
    http_response_code(403);
    require __DIR__ . '/includes/forbidden.php';
    exit;
}

$pdo = db();

$event = trim((string) ($_GET['event'] ?? ''));
$query = trim((string) ($_GET['q'] ?? ''));
$date  = trim((string) ($_GET['date'] ?? ''));
$page  = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 40;

$where = [];
$params = [];
if ($event !== '') {
    $where[] = 'event_type = :event';
    $params[':event'] = $event;
}
if ($query !== '') {
    $where[] = '(username LIKE :q OR details LIKE :q OR ip_address LIKE :q)';
    $params[':q'] = '%' . $query . '%';
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $where[] = 'DATE(created_at) = :day';
    $params[':day'] = $date;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM auth_audit_logs' . $whereSql);
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare(
    'SELECT id, event_type, username, user_id, ip_address, user_agent, details, created_at
     FROM auth_audit_logs' . $whereSql . ' ORDER BY created_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$events = $pdo->query('SELECT DISTINCT event_type FROM auth_audit_logs ORDER BY event_type')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle    = 'Audit Logs';
$pageSubtitle = 'Authentication, account, device, and manual review audit trail.';
$activeNav    = 'audit';

require __DIR__ . '/includes/header.php';

function event_badge(string $type): string
{
    if (str_contains($type, 'success') || str_contains($type, 'created') || str_contains($type, 'registered')) {
        return 'badge-ok';
    }
    if (str_contains($type, 'failed') || str_contains($type, 'failure') || str_contains($type, 'csrf')) {
        return 'badge-warn';
    }
    if (str_contains($type, 'deleted')) {
        return 'badge-cat-fire';
    }
    return 'badge-neutral';
}
?>

<section class="card">
  <div class="card-head">
    <div>
      <h2>Audit Trail</h2>
      <p class="card-sub"><?= number_format($totalRows) ?> event(s) recorded · newest first</p>
    </div>
    <span class="badge badge-accent mono">Admin only</span>
  </div>

  <form class="filter-bar" method="get" action="./audit_logs.php">
    <label class="field search">
      <span class="field-label">Search</span>
      <input type="search" name="q" value="<?= e($query) ?>" placeholder="Username, IP, details">
    </label>
    <label class="field">
      <span class="field-label">Event type</span>
      <select name="event">
        <option value="">All events</option>
        <?php foreach ($events as $option): ?>
          <option value="<?= e($option) ?>" <?= $event === $option ? 'selected' : '' ?>><?= e($option) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="field">
      <span class="field-label">Date</span>
      <input type="date" name="date" value="<?= e($date) ?>">
    </label>
    <button class="btn btn-primary btn-sm" type="submit">Filter</button>
    <a class="btn btn-ghost btn-sm" href="./audit_logs.php">Reset</a>
  </form>

  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr><th>Timestamp</th><th>Event</th><th>Account</th><th>Details</th><th>IP Address</th><th>User Agent</th></tr>
      </thead>
      <tbody>
        <?php if (!$logs): ?>
          <tr><td colspan="6" class="table-empty">No audit events match the selected filters.</td></tr>
        <?php endif; ?>
        <?php foreach ($logs as $log): ?>
          <tr>
            <td class="mono text-sm nowrap"><?= e(fmt_dt($log['created_at'])) ?></td>
            <td><span class="badge <?= event_badge($log['event_type']) ?>"><?= e($log['event_type']) ?></span></td>
            <td class="mono text-sm"><?= e($log['username'] ?? '—') ?></td>
            <td class="text-sm"><?= e($log['details'] ?? '—') ?></td>
            <td class="mono text-sm"><?= e($log['ip_address'] ?? '—') ?></td>
            <td class="text-xs muted" style="max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($log['user_agent'] ?? '') ?>">
              <?= e($log['user_agent'] ?? '—') ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalPages > 1): ?>
    <div class="row-gap" style="justify-content:space-between;padding:12px 16px;border-top:1px solid var(--border-soft)">
      <span class="text-xs muted mono">Page <?= $page ?> of <?= $totalPages ?></span>
      <div class="row-gap" style="gap:6px">
        <?php
        $baseParams = array_filter(['event' => $event, 'q' => $query, 'date' => $date]);
        $prevUrl = './audit_logs.php?' . http_build_query($baseParams + ['page' => max(1, $page - 1)]);
        $nextUrl = './audit_logs.php?' . http_build_query($baseParams + ['page' => min($totalPages, $page + 1)]);
        ?>
        <a class="btn btn-ghost btn-sm <?= $page <= 1 ? 'hidden' : '' ?>" href="<?= e($prevUrl) ?>">Previous</a>
        <a class="btn btn-ghost btn-sm <?= $page >= $totalPages ? 'hidden' : '' ?>" href="<?= e($nextUrl) ?>">Next</a>
      </div>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
