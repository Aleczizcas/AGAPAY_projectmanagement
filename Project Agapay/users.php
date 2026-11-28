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
    $token = (string) ($_POST['_csrf'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!csrf_valid($token)) {
        $errors[] = 'Security token expired. Reload the page and try again.';
    } else {
        try {
            if ($action === 'create') {
                $username = strtolower(trim((string) ($_POST['username'] ?? '')));
                $fullName = trim((string) ($_POST['full_name'] ?? ''));
                $role = (string) ($_POST['role'] ?? 'command_center');
                $password = (string) ($_POST['password'] ?? '');

                if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
                    $errors[] = 'Username must be 3–60 characters using letters, numbers, dots, dashes or underscores.';
                }
                if ($fullName === '' || mb_strlen($fullName) > 120) {
                    $errors[] = 'A full name is required (maximum 120 characters).';
                }
                if (!in_array($role, ['admin', 'command_center'], true)) {
                    $errors[] = 'Select a valid role.';
                }
                if (strlen($password) < 8) {
                    $errors[] = 'Passwords must be at least 8 characters.';
                }

                if (!$errors) {
                    $exists = $pdo->prepare('SELECT id FROM authorized_users WHERE username = ? LIMIT 1');
                    $exists->execute([$username]);
                    if ($exists->fetch()) {
                        $errors[] = 'That username is already registered.';
                    } else {
                        $stmt = $pdo->prepare(
                            'INSERT INTO authorized_users (username, password_hash, full_name, role, is_active, created_at)
                             VALUES (?, ?, ?, ?, 1, ?)'
                        );
                        $stmt->execute([$username, password_hash($password, PASSWORD_BCRYPT), $fullName, $role, now_sql()]);
                        audit_log('user_created', 'Created ' . $username . ' (' . $role . ')');
                        flash_set('success', 'Personnel account “' . $username . '” created.');
                        redirect('./users.php');
                    }
                }
            } elseif ($action === 'update') {
                $id = (int) ($_POST['user_id'] ?? 0);
                $fullName = trim((string) ($_POST['full_name'] ?? ''));
                $role = (string) ($_POST['role'] ?? 'command_center');

                $target = $pdo->prepare('SELECT id, username, role, is_active FROM authorized_users WHERE id = ? LIMIT 1');
                $target->execute([$id]);
                $user = $target->fetch();

                if (!$user) {
                    $errors[] = 'Account not found.';
                } elseif ($fullName === '') {
                    $errors[] = 'Full name cannot be empty.';
                } elseif (!in_array($role, ['admin', 'command_center'], true)) {
                    $errors[] = 'Select a valid role.';
                } elseif ($id === (int) $AGAPAY_USER['id'] && $role !== 'admin') {
                    $errors[] = 'You cannot remove your own administrator role.';
                } elseif ($user['role'] === 'admin' && $role !== 'admin') {
                    $admins = (int) $pdo->query("SELECT COUNT(*) FROM authorized_users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
                    if ($admins <= 1) {
                        $errors[] = 'At least one active administrator account must remain.';
                    }
                }

                if (!$errors) {
                    $pdo->prepare('UPDATE authorized_users SET full_name = ?, role = ? WHERE id = ?')->execute([$fullName, $role, $id]);
                    audit_log('user_updated', 'Updated ' . $user['username'] . ' → ' . $role);
                    flash_set('success', 'Account updated.');
                    redirect('./users.php');
                }
            } elseif ($action === 'toggle') {
                $id = (int) ($_POST['user_id'] ?? 0);
                $target = $pdo->prepare('SELECT id, username, role, is_active FROM authorized_users WHERE id = ? LIMIT 1');
                $target->execute([$id]);
                $user = $target->fetch();

                if (!$user) {
                    $errors[] = 'Account not found.';
                } elseif ($id === (int) $AGAPAY_USER['id']) {
                    $errors[] = 'You cannot deactivate the account you are signed in with.';
                } else {
                    $newState = (int) $user['is_active'] === 1 ? 0 : 1;
                    if ($newState === 0 && $user['role'] === 'admin') {
                        $admins = (int) $pdo->query("SELECT COUNT(*) FROM authorized_users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
                        if ($admins <= 1) {
                            $errors[] = 'At least one active administrator account must remain.';
                        }
                    }
                    if (!$errors) {
                        $pdo->prepare('UPDATE authorized_users SET is_active = ? WHERE id = ?')->execute([$newState, $id]);
                        audit_log('user_status_changed', $user['username'] . ' → ' . ($newState ? 'active' : 'inactive'));
                        flash_set('success', 'Account “' . $user['username'] . '” is now ' . ($newState ? 'active' : 'inactive') . '.');
                        redirect('./users.php');
                    }
                }
            } elseif ($action === 'reset_password') {
                $id = (int) ($_POST['user_id'] ?? 0);
                $password = (string) ($_POST['new_password'] ?? '');
                $target = $pdo->prepare('SELECT username FROM authorized_users WHERE id = ? LIMIT 1');
                $target->execute([$id]);
                $user = $target->fetch();

                if (!$user) {
                    $errors[] = 'Account not found.';
                } elseif (strlen($password) < 8) {
                    $errors[] = 'The new password must be at least 8 characters.';
                } else {
                    $pdo->prepare('UPDATE authorized_users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_BCRYPT), $id]);
                    audit_log('user_password_reset', 'Password reset for ' . $user['username']);
                    flash_set('success', 'Password reset for “' . $user['username'] . '”.');
                    redirect('./users.php');
                }
            }
        } catch (Throwable $e) {
            $errors[] = 'The account action could not be completed.';
        }
    }
}

$users = $pdo->query(
    "SELECT id, username, full_name, role, is_active, last_login_at, created_at
     FROM authorized_users ORDER BY role = 'admin' DESC, username"
)->fetchAll();

$pageTitle    = 'Personnel Accounts';
$pageSubtitle = 'Authorized CDRRMO personnel with Command Center access.';
$activeNav    = 'users';

require __DIR__ . '/includes/header.php';
?>

<?php foreach ($errors as $error): ?>
  <div class="alert alert-danger"><?= e($error) ?></div>
<?php endforeach; ?>

<div class="split-grid">
  <section class="card">
    <div class="card-head">
      <div>
        <h2>Registered Personnel</h2>
        <p class="card-sub"><?= count($users) ?> account(s) · live database check on every sign-in</p>
      </div>
    </div>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr><th>Username</th><th>Personnel</th><th>Role</th><th>Status</th><th>Last Sign-in</th><th>Actions</th></tr>
        </thead>
        <tbody>
          <?php foreach ($users as $user): ?>
            <tr>
              <td class="mono"><?= e($user['username']) ?></td>
              <td><?= e($user['full_name']) ?></td>
              <td>
                <span class="badge <?= $user['role'] === 'admin' ? 'badge-accent' : 'badge-neutral' ?>">
                  <?= $user['role'] === 'admin' ? 'ADMINISTRATOR' : 'COMMAND CENTER' ?>
                </span>
              </td>
              <td>
                <?= (int) $user['is_active'] === 1
                  ? '<span class="badge badge-ok">ACTIVE</span>'
                  : '<span class="badge badge-warn">INACTIVE</span>' ?>
              </td>
              <td class="mono text-sm"><?= e(fmt_dt($user['last_login_at'], 'M j, Y g:i A')) ?></td>
              <td>
                <div class="row-gap" style="gap:6px">
                  <form method="post" action="./users.php" onsubmit="return true">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= (int) $user['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                  </form>
                  <details>
                    <summary class="btn btn-ghost btn-sm" style="display:inline-flex;cursor:pointer">Edit</summary>
                    <div style="margin-top:8px;min-width:230px">
                      <form method="post" action="./users.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                        <label class="field" style="margin-bottom:6px">
                          <span class="field-label">Full name</span>
                          <input type="text" name="full_name" value="<?= e($user['full_name']) ?>" required>
                        </label>
                        <label class="field" style="margin-bottom:6px">
                          <span class="field-label">Role</span>
                          <select name="role">
                            <option value="command_center" <?= $user['role'] === 'command_center' ? 'selected' : '' ?>>Command Center Operator</option>
                            <option value="admin" <?= $user['role'] === 'admin' ? 'selected' : '' ?>>Administrator</option>
                          </select>
                        </label>
                        <button class="btn btn-primary btn-sm btn-block" type="submit">Save changes</button>
                      </form>
                      <form method="post" action="./users.php" style="margin-top:8px">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                        <label class="field" style="margin-bottom:6px">
                          <span class="field-label">New password</span>
                          <input type="password" name="new_password" minlength="8" placeholder="Minimum 8 characters" required>
                        </label>
                        <button class="btn btn-ghost btn-sm btn-block" type="submit">Reset password</button>
                      </form>
                    </div>
                  </details>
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
      <h2>Create Personnel Account</h2>
    </div>
    <div class="card-body">
      <form method="post" action="./users.php" class="form-grid" style="grid-template-columns:1fr">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <label class="field">
          <span class="field-label">Username</span>
          <input type="text" name="username" required pattern="[A-Za-z0-9._\-]{3,60}" placeholder="e.g. operator2">
        </label>
        <label class="field">
          <span class="field-label">Full name</span>
          <input type="text" name="full_name" required maxlength="120" placeholder="e.g. Ana R. Reyes">
        </label>
        <label class="field">
          <span class="field-label">Role</span>
          <select name="role">
            <option value="command_center">Command Center Operator</option>
            <option value="admin">Administrator</option>
          </select>
        </label>
        <label class="field">
          <span class="field-label">Temporary password</span>
          <input type="password" name="password" required minlength="8" placeholder="Minimum 8 characters">
        </label>
        <button class="btn btn-primary btn-block" type="submit">Create account</button>
      </form>
      <p class="text-xs muted mt-16">
        Passwords are stored as bcrypt hashes via <code>password_hash()</code>. Deactivated accounts fail the
        live <code>is_active</code> database check on every protected page.
      </p>
    </div>
  </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
