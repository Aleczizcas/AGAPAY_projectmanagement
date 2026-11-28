<?php
declare(strict_types=1);

/**
 * AGAPAY — incremental schema + seed upgrades.
 *
 * Shared by database/install.php (fresh setup) and database/migrate_updates.php
 * (existing agapay_db). Every operation is idempotent: running it twice is safe.
 */

/** Column names that currently exist on a table in the active database. */
function agapay_table_columns(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Adds the columns introduced by the location + SIM/cellular upgrade.
 *
 * @return list<string> human readable log lines
 */
function agapay_apply_schema_updates(PDO $pdo): array
{
    $wanted = [
        'authorized_devices' => [
            'sim_status'          => "ENUM('ACTIVE','NO_SIM','SIM_ERROR') NOT NULL DEFAULT 'ACTIVE'",
            'sim_number'          => 'VARCHAR(30) NULL',
            'sim_carrier'         => "VARCHAR(50) NOT NULL DEFAULT 'Smart LTE'",
            'network_type'        => "VARCHAR(30) NOT NULL DEFAULT '4G LTE'",
            'network_status'      => "ENUM('CONNECTED','WEAK','OFFLINE') NOT NULL DEFAULT 'CONNECTED'",
            'signal_strength_dbm' => 'INT NOT NULL DEFAULT -72',
            'data_usage_bytes'    => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'data_allowance_mb'   => 'INT UNSIGNED NOT NULL DEFAULT 500',
        ],
        'incident_reports' => [
            'location_address' => 'VARCHAR(255) NULL',
            'sim_carrier'      => 'VARCHAR(50) NULL',
            'network_type'     => 'VARCHAR(30) NULL',
        ],
    ];

    $log = [];
    foreach ($wanted as $table => $columns) {
        $existing = agapay_table_columns($pdo, $table);
        if (!$existing) {
            continue;
        }
        foreach ($columns as $column => $definition) {
            if (in_array($column, $existing, true)) {
                continue;
            }
            $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
            $log[] = $table . '.' . $column . ' added';
        }
    }
    return $log;
}

/**
 * Seeds / refreshes the ERICKA & JIEN accounts, the Biñan City addresses on
 * existing reports and the SIM / cellular / data-usage state of each unit.
 *
 * @return list<string> human readable log lines
 */
function agapay_seed_updates(PDO $pdo): array
{
    $log = [];

    /* ------------------------------------------------------------------
     * 1. Accounts — rename the legacy seeds and enforce the new identities
     * ---------------------------------------------------------------- */
    $legacyMap = ['admin' => 'erika', 'operator1' => 'jien'];
    foreach ($legacyMap as $old => $new) {
        $newExists = $pdo->prepare('SELECT id FROM authorized_users WHERE username = ? LIMIT 1');
        $newExists->execute([$new]);
        $alreadyNew = (bool) $newExists->fetch();
        if ($alreadyNew) {
            continue;
        }
        $oldRow = $pdo->prepare('SELECT id FROM authorized_users WHERE username = ? LIMIT 1');
        $oldRow->execute([$old]);
        if ($oldRow->fetch()) {
            $pdo->prepare('UPDATE authorized_users SET username = ? WHERE username = ?')->execute([$new, $old]);
            $log[] = 'Account ' . $old . ' renamed to ' . $new;
        }
    }

    $accounts = [
        ['erika', 'Admin@2026', 'Erika', 'admin'],
        ['jien', 'Operator@2026', 'Jien', 'command_center'],
    ];
    foreach ($accounts as [$username, $password, $fullName, $role]) {
        $stmt = $pdo->prepare('SELECT id, password_hash, full_name, role, is_active FROM authorized_users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if (!$row) {
            $pdo->prepare(
                'INSERT INTO authorized_users (username, password_hash, full_name, role, is_active, created_at)
                 VALUES (?, ?, ?, ?, 1, ?)'
            )->execute([$username, password_hash($password, PASSWORD_BCRYPT), $fullName, $role, now_sql()]);
            $log[] = 'Account ' . $username . ' created (' . $fullName . ')';
            continue;
        }

        $needsHash = !password_verify($password, (string) $row['password_hash']);
        $pdo->prepare(
            'UPDATE authorized_users SET full_name = ?, role = ?, is_active = 1' . ($needsHash ? ', password_hash = ?' : '') . ' WHERE id = ?'
        )->execute($needsHash
            ? [$fullName, $role, password_hash($password, PASSWORD_BCRYPT), (int) $row['id']]
            : [$fullName, $role, (int) $row['id']]);
        $log[] = 'Account ' . $username . ' → ' . $fullName . ' (' . $role . ')';
    }

    /* ------------------------------------------------------------------
     * 2. Specific location addresses for existing reports with a fix
     * ---------------------------------------------------------------- */
    $rows = $pdo->query(
        'SELECT id, latitude, longitude FROM incident_reports
         WHERE gps_available = 1 AND (location_address IS NULL OR location_address = \'\')'
    )->fetchAll();

    $updateAddress = $pdo->prepare('UPDATE incident_reports SET location_address = ? WHERE id = ?');
    $resolved = 0;
    foreach ($rows as $row) {
        $lat = $row['latitude'] !== null ? (float) $row['latitude'] : null;
        $lng = $row['longitude'] !== null ? (float) $row['longitude'] : null;
        $address = agapay_resolve_address($lat, $lng);
        if ($address !== null) {
            $updateAddress->execute([$address, (int) $row['id']]);
            $resolved++;
        }
    }
    if ($resolved > 0) {
        $log[] = $resolved . ' report location address(es) resolved';
    }

    // Reports without a fix must never carry an address.
    $cleared = $pdo->exec(
        "UPDATE incident_reports SET location_address = NULL
         WHERE gps_available = 0 AND location_address IS NOT NULL"
    );
    if (is_int($cleared) && $cleared > 0) {
        $log[] = $cleared . ' location address(es) cleared on GPS-unavailable reports';
    }

    /* ------------------------------------------------------------------
     * 3. SIM / cellular / data-usage seed on each carabiner unit
     * ---------------------------------------------------------------- */
    $simDefaults = [
        'AGAPAY-01' => ['0917-XXX-1024', 'Smart LTE', '4G LTE', 'CONNECTED', -68, 500],
        'AGAPAY-02' => ['0918-XXX-2048', 'Globe LTE', '4G LTE', 'WEAK', -98, 500],
    ];

    $deviceRows = $pdo->query('SELECT id, device_code, sim_number, sim_carrier FROM authorized_devices')->fetchAll();
    $usageByDevice = [];
    foreach ($pdo->query('SELECT device_id, COALESCE(SUM(payload_bytes), 0) AS used FROM incident_reports GROUP BY device_id') as $row) {
        $usageByDevice[(int) $row['device_id']] = (int) $row['used'];
    }

    foreach ($deviceRows as $device) {
        $code = (string) $device['device_code'];
        $default = $simDefaults[$code] ?? ['0919-XXX-0000', 'DITO 4G', '4G LTE', 'CONNECTED', -75, 500];
        [$number, $carrier, $networkType, $networkStatus, $signal, $allowance] = $default;

        $pdo->prepare(
            'UPDATE authorized_devices
             SET sim_number = COALESCE(NULLIF(sim_number, \'\'), ?),
                 sim_carrier = ?, network_type = ?, network_status = ?, signal_strength_dbm = ?,
                 data_allowance_mb = ?, data_usage_bytes = ?
             WHERE id = ?'
        )->execute([
            $number,
            $carrier,
            $networkType,
            $networkStatus,
            $signal,
            $allowance,
            $usageByDevice[(int) $device['id']] ?? 0,
            (int) $device['id'],
        ]);
        $log[] = 'SIM & data state refreshed for ' . $code . ' (' . $carrier . ')';
    }

    return $log;
}
