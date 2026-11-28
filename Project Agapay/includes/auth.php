<?php
declare(strict_types=1);

/**
 * AGAPAY — protected page guard.
 * Include at the top of every authenticated web page:
 *     require __DIR__ . '/includes/auth.php';
 */

require_once __DIR__ . '/config.php';

$AGAPAY_USER = require_login();
