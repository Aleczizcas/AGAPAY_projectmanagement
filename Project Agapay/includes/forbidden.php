<?php
/** Rendered when a signed-in account lacks the required role. */
if (!defined('AGAPAY_APP_NAME')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Access Restricted · AGAPAY</title>
<link rel="stylesheet" href="./assets/css/app.css">
</head>
<body class="plain-body">
  <main class="auth-shell">
    <section class="auth-card" style="max-width:520px">
      <div class="auth-brand">
        <span class="brand-mark">AG</span>
        <div>
          <h1>Access Restricted</h1>
          <p>Biñan City CDRRMO · AGAPAY Command Center</p>
        </div>
      </div>
      <p class="muted" style="margin:18px 0 22px">
        Your account does not have the <strong>Administrator</strong> role required for this module.
        Contact an authorized CDRRMO administrator if you need elevated access.
      </p>
      <div class="row-gap">
        <a class="btn btn-primary" href="./dashboard.php">Return to Dashboard</a>
        <a class="btn btn-ghost" href="./logout.php">Sign Out</a>
      </div>
    </section>
  </main>
</body>
</html>
