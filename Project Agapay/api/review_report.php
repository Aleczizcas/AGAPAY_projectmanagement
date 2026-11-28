<?php
declare(strict_types=1);

/**
 * AGAPAY — manual Command Center review endpoint.
 *
 * POST ./api/review_report.php  (JSON body or form encoded)
 * Requires an authenticated session AND a valid CSRF token
 * (header X-CSRF-Token, or the `_csrf` form field).
 *
 * Body: { report_id: int, status: "REVIEWED"|"CONFIRMED_RECEIVED", review_note: string }
 *
 * This is a human monitoring action only. It does not dispatch responders,
 * classify severity, or prioritize incidents.
 */

require_once __DIR__ . '/../includes/config.php';

$user = require_login_api();

if (!is_post()) {
    header('Allow: POST');
    json_response(['ok' => false, 'error' => 'method_not_allowed', 'message' => 'POST required.'], 405);
}

$raw = (string) file_get_contents('php://input');
$payload = [];
if ($raw !== '' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}
if (!$payload) {
    $payload = $_POST;
}

$csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['_csrf'] ?? ''));
if (!csrf_valid($csrf)) {
    json_response(['ok' => false, 'error' => 'csrf_failed', 'message' => 'Security token expired. Refresh the page and try again.'], 403);
}

$reportId = (int) ($payload['report_id'] ?? 0);
$status = (string) ($payload['status'] ?? 'REVIEWED');
$note = trim((string) ($payload['review_note'] ?? ''));

if ($reportId <= 0) {
    json_response(['ok' => false, 'error' => 'invalid_report', 'message' => 'A valid report_id is required.'], 422);
}
if (!in_array($status, ['REVIEWED', 'CONFIRMED_RECEIVED'], true)) {
    json_response(['ok' => false, 'error' => 'invalid_status', 'message' => 'status must be REVIEWED or CONFIRMED_RECEIVED.'], 422);
}
if (mb_strlen($note) > 2000) {
    json_response(['ok' => false, 'error' => 'note_too_long', 'message' => 'Review notes are limited to 2000 characters.'], 422);
}
if ($status === 'REVIEWED' && $note === '') {
    json_response(['ok' => false, 'error' => 'note_required', 'message' => 'Add a short human monitoring note before saving the review.'], 422);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id, report_code, status FROM incident_reports WHERE id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) {
        json_response(['ok' => false, 'error' => 'not_found', 'message' => 'Report not found.'], 404);
    }

    if ($status === 'REVIEWED') {
        $update = $pdo->prepare(
            'UPDATE incident_reports SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?'
        );
        $update->execute([$status, $note, (int) $user['id'], now_sql(), $reportId]);
    } else {
        $update = $pdo->prepare(
            'UPDATE incident_reports SET status = ?, review_note = NULL, reviewed_by = NULL, reviewed_at = NULL WHERE id = ?'
        );
        $update->execute([$status, $reportId]);
    }

    audit_log(
        'report_review',
        ($status === 'REVIEWED' ? 'Marked reviewed' : 'Review cleared') . ' for ' . $report['report_code'],
        $user['username'],
        (int) $user['id']
    );

    json_response([
        'ok'            => true,
        'report_id'     => (int) $reportId,
        'report_code'   => $report['report_code'],
        'status'        => $status,
        'review_note'   => $status === 'REVIEWED' ? $note : null,
        'reviewed_by'   => $status === 'REVIEWED' ? $user['full_name'] : null,
        'reviewed_at'   => $status === 'REVIEWED' ? now_sql() : null,
        'message'       => $status === 'REVIEWED'
            ? 'Manual review saved. No automated dispatch was performed.'
            : 'Review cleared — report returned to confirmed-received state.',
    ]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => 'server_error', 'message' => 'Unable to save the review.'], 500);
}
