<?php
declare(strict_types=1);

require __DIR__ . '/includes/auth.php';

$pdo = db();
$errors = [];

if (is_post()) {
    if (!csrf_valid((string) ($_POST['_csrf'] ?? ''))) {
        $errors[] = 'Security token expired. Reload the page and try again.';
    } else {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        if ($current === '' || $new === '' || $confirm === '') {
            $errors[] = 'Complete all password fields.';
        } elseif (strlen($new) < 8) {
            $errors[] = 'The new password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $errors[] = 'The new password and confirmation do not match.';
        } elseif ($new === $current) {
            $errors[] = 'Choose a password different from your current one.';
        } else {
            try {
                $stmt = $pdo->prepare('SELECT password_hash FROM authorized_users WHERE id = ? LIMIT 1');
                $stmt->execute([(int) $AGAPAY_USER['id']]);
                $hash = (string) $stmt->fetchColumn();

                if (!password_verify($current, $hash)) {
                    $errors[] = 'Your current password is incorrect.';
                    audit_log('password_change_failed', 'Incorrect current password');
                } else {
                    $pdo->prepare('UPDATE authorized_users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($new, PASSWORD_BCRYPT), (int) $AGAPAY_USER['id']]);
                    audit_log('password_changed', 'Password changed by account owner');
                    session_regenerate_id(true);
                    flash_set('success', 'Your password has been updated.');
                    redirect('./profile.php');
                }
            } catch (Throwable $e) {
                $errors[] = 'The password could not be updated.';
            }
        }
    }
}

$user = current_user();
$reviewCount = 0;
try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM incident_reports WHERE reviewed_by = ?');
    $stmt->execute([(int) $user['id']]);
    $reviewCount = (int) $stmt->fetchColumn();
} catch (Throwable $e) {
    $reviewCount = 0;
}

$initials = strtoupper(substr((string) $user['full_name'], 0, 1) . (str_contains((string) $user['full_name'], ' ') ? substr(strrchr((string) $user['full_name'], ' '), 1, 1) : ''));

$pageTitle    = 'My Profile';
$pageSubtitle = 'Account overview for the signed-in CDRRMO personnel member.';
$activeNav    = 'profile';

require __DIR__ . '/includes/header.php';
?>

<?php foreach ($errors as $error): ?>
  <div class="alert alert-danger"><?= e($error) ?></div>
<?php endforeach; ?>

<div class="split-grid">
  <section class="card">
    <div class="card-head">
      <div class="profile-head">
        <div class="profile-avatar"><?= e($initials) ?></div>
        <div>
          <h2><?= e($user['full_name']) ?></h2>
          <p class="card-sub">
            <?= $user['role'] === 'admin' ? 'Administrator · full Command Center access' : 'Command Center Operator' ?>
          </p>
        </div>
      </div>
      <span class="badge badge-ok">ACTIVE</span>
    </div>
    <div class="card-body">
      <dl class="kv-list">
        <div class="kv-row"><dt>Username</dt><dd class="mono"><?= e($user['username']) ?></dd></div>
        <div class="kv-row"><dt>Role</dt><dd><?= $user['role'] === 'admin' ? 'Administrator' : 'Command Center Operator' ?></dd></div>
        <div class="kv-row"><dt>Account created</dt><dd class="mono"><?= e(fmt_dt($user['created_at'])) ?></dd></div>
        <div class="kv-row"><dt>Last sign-in</dt><dd class="mono"><?= e(fmt_dt($user['last_login_at'])) ?></dd></div>
        <div class="kv-row"><dt>Manual reviews saved</dt><dd class="mono"><?= number_format($reviewCount) ?></dd></div>
        <div class="kv-row"><dt>Organization</dt><dd>Biñan City CDRRMO</dd></div>
        <div class="kv-row"><dt>Session cookie</dt><dd class="mono text-xs">HttpOnly · SameSite=Strict</dd></div>
      </dl>

      <div class="alert alert-info mt-16" style="margin-bottom:0">
        <strong>Read-only account overview.</strong> Personnel details, roles, and activation are managed by an
        administrator in Personnel Accounts. Guardian or trusted-contact editing is outside the approved AGAPAY scope.
      </div>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Change My Password</h2>
    </div>
    <div class="card-body">
      <form method="post" action="./profile.php" class="form-grid" style="grid-template-columns:1fr">
        <?= csrf_field() ?>
        <label class="field">
          <span class="field-label">Current password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
        <label class="field">
          <span class="field-label">New password</span>
          <input type="password" name="new_password" required minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters">
        </label>
        <label class="field">
          <span class="field-label">Confirm new password</span>
          <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password">
        </label>
        <button class="btn btn-primary btn-block" type="submit">Update password</button>
      </form>
      <p class="text-xs muted mt-16">
        Passwords are stored as bcrypt hashes. Changing your password rotates your session identifier.
      </p>
    </div>
  </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
