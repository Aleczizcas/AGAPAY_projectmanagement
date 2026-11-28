<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

if (current_user() !== null) {
    redirect('./dashboard.php');
}

$error = '';
$username = '';
$next = (string) ($_GET['next'] ?? '');
if ($next !== '' && (!str_starts_with($next, '/') || str_contains($next, '://'))) {
    $next = '';
}

if (is_post()) {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $token    = (string) ($_POST['_csrf'] ?? '');

    if (!csrf_valid($token)) {
        $error = 'Your session expired. Please try signing in again.';
        audit_log('login_csrf_failure', 'Invalid CSRF token on login form', $username !== '' ? $username : null);
    } elseif ($username === '' || $password === '') {
        $error = 'Enter both your username and password.';
    } else {
        try {
            $stmt = db()->prepare('SELECT id, username, password_hash, full_name, role, is_active FROM authorized_users WHERE username = ? LIMIT 1');
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'Invalid username or password.';
                audit_log('login_failed', 'Unknown username', $username);
            } elseif ((int) $user['is_active'] !== 1) {
                $error = 'This account has been deactivated. Contact a CDRRMO administrator.';
                audit_log('login_failed', 'Deactivated account', $username, (int) $user['id']);
            } elseif (!password_verify($password, (string) $user['password_hash'])) {
                $error = 'Invalid username or password.';
                audit_log('login_failed', 'Wrong password', $username, (int) $user['id']);
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']   = (int) $user['id'];
                $_SESSION['user_name'] = $user['full_name'];
                $_SESSION['user_role'] = $user['role'];
                $_SESSION['_csrf']     = bin2hex(random_bytes(32));

                db()->prepare('UPDATE authorized_users SET last_login_at = ? WHERE id = ?')->execute([now_sql(), (int) $user['id']]);
                audit_log('login_success', 'Signed in as ' . $user['role'], $user['username'], (int) $user['id']);

                if ($next !== '') {
                    redirect($next);
                }
                redirect('./dashboard.php');
            }
        } catch (RuntimeException $e) {
            $error = 'Database unavailable. Start MySQL in the XAMPP Control Panel and run database/install.php.';
        }
    }
}

$flashNext = '';
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign In · AGAPAY Command Center</title>
<meta name="description" content="Biñan City CDRRMO Emergency Incident Monitoring Portal">
<link rel="stylesheet" href="./assets/css/app.css">
<script>
  (function () {
    try {
      var t = localStorage.getItem('agapay.theme');
      if (t === 'light' || t === 'dark') { document.documentElement.setAttribute('data-theme', t); }
    } catch (e) {}
  })();
</script>
</head>
<body class="auth-body">
  <div class="auth-grid-bg" aria-hidden="true"></div>
  <main class="auth-shell">
    <section class="auth-panel">
      <header class="auth-brand">
        <span class="brand-mark brand-mark-lg">AG</span>
        <div>
          <p class="auth-eyebrow">Biñan City Disaster Risk Reduction and Management Office</p>
          <h1>AGAPAY <span>Command Center</span></h1>
          <p class="auth-sub">Emergency Incident Monitoring Portal</p>
        </div>
      </header>

      <p class="auth-lede">
        Carabiner-attached IoT emergency incident reporting and monitoring.
        Authorized CDRRMO personnel only.
      </p>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="./login.php<?= $next !== '' ? '?next=' . e(rawurlencode($next)) : '' ?>" class="auth-form" autocomplete="on">
        <?= csrf_field() ?>
        <label class="field">
          <span class="field-label">Username</span>
          <input type="text" name="username" id="username" value="<?= e($username) ?>" required autofocus
                 autocomplete="username" spellcheck="false" placeholder="e.g. erika or jien">
        </label>

        <label class="field">
          <span class="field-label">Password</span>
          <span class="password-wrap">
            <input type="password" name="password" id="password" required autocomplete="current-password" placeholder="••••••••••">
            <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password">
              <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </span>
        </label>

        <button type="submit" class="btn btn-primary btn-block btn-lg">Sign In to Command Center</button>
      </form>

      <div class="auth-demo">
        <p class="auth-demo-title">Demo accounts provisioned by the installer</p>
        <div class="auth-demo-grid">
          <div><span>Erika · Administrator</span><code>erika / Admin@2026</code></div>
          <div><span>Jien · Command Center</span><code>jien / Operator@2026</code></div>
        </div>
      </div>

      <footer class="auth-footer">
        <p>AGAPAY is a supplementary incident reporting tool. Incident verification, severity assessment,
          prioritization, and responder dispatch remain the responsibility of authorized Biñan City CDRRMO personnel.</p>
        <p class="mono">AGAPAY v1.0 · ESP32-S3 · NEO-M8N GNSS · SIMCom A7670SA</p>
      </footer>
    </section>

    <aside class="auth-side" aria-hidden="true">
      <div class="auth-side-inner">
        <div class="radar">
          <span class="radar-ring"></span>
          <span class="radar-ring"></span>
          <span class="radar-ring"></span>
          <span class="radar-sweep"></span>
          <span class="radar-blip blip-1"></span>
          <span class="radar-blip blip-2"></span>
          <span class="radar-blip blip-3"></span>
        </div>
        <h2>Live incident telemetry</h2>
        <ul class="auth-side-list">
          <li><span class="dot dot-police"></span> Police Assistance</li>
          <li><span class="dot dot-medical"></span> Medical Assistance</li>
          <li><span class="dot dot-fire"></span> Fire Assistance</li>
        </ul>
        <p class="mono auth-side-note">Three fixed assistance categories · Camera and One-Touch SOS reporting · GNSS primary time, DS3231 RTC backup</p>
      </div>
    </aside>
  </main>

  <script>
    document.getElementById('togglePassword').addEventListener('click', function () {
      var input = document.getElementById('password');
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      this.classList.toggle('is-on', show);
    });
  </script>
</body>
</html>
