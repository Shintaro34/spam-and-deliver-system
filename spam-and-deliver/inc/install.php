<?php
declare(strict_types=1);

/** Database installer: creates the tables, loads demo data and creates the first owner account. */

/** Run every statement in an .sql file (comment lines starting with -- are skipped). */
function sd_run_sql_file(PDO $pdo, string $file): void
{
    $sql = '';
    foreach (file($file) as $line) {
        if (str_starts_with(ltrim($line), '--')) { continue; }
        $sql .= $line;
    }
    foreach (explode(';', $sql) as $stmt) {
        if (trim($stmt) !== '') { $pdo->exec($stmt); }
    }
}

/**
 * Demo menu: the four musubi packs (name, icon, description, price in pesos, sample stock).
 * Used by setup and by "Reset demo data". To change the menu later, use Admin > Inventory,
 * or edit this list and press "Reset demo data" (that also clears all bookings).
 */
function sd_seed_services(PDO $pdo): void
{
    $svc = $pdo->prepare('INSERT INTO services (name, emoji, description, price, stock, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)');
    foreach ([
        ['5 Musubi',  '🍙', 'Pack of 5 musubi pieces.',  250,  20],
        ['10 Musubi', '🍙', 'Pack of 10 musubi pieces.', 500,  4],
        ['20 Musubi', '🍙', 'Pack of 20 musubi pieces.', 1000, 8],
        ['30 Musubi', '🍙', 'Pack of 30 musubi pieces.', 1500, 0],
    ] as $s) {
        $svc->execute([$s[0], $s[1], $s[2], $s[3], $s[4], sd_now()]);
    }
}

/** Demo time slots and the number of bookings one slot can take. */
function sd_seed_schedule(PDO $pdo): void
{
    $slot = $pdo->prepare('INSERT INTO time_slots (label, sort_order) VALUES (?, ?)');
    foreach (['09:00 AM', '11:00 AM', '01:00 PM', '03:00 PM', '05:00 PM'] as $i => $label) { $slot->execute([$label, $i + 1]); }
    sd_set_setting($pdo, 'max_per_slot', '3');
}

/** All demo data: services, time slots and settings. */
function sd_seed(PDO $pdo): void
{
    sd_seed_services($pdo);
    sd_seed_schedule($pdo);
}

function sd_is_installed(PDO $pdo): bool
{
    try {
        return (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false; // tables do not exist yet
    }
}

/**
 * Create the database (MySQL), the tables, the demo data and the first owner.
 * Returns ['ok'=>true] or ['ok'=>false,'error'=>...].
 */
function sd_install(array $owner): array
{
    $c = sd_config();
    $driver = $c['db_driver'] ?? 'mysql';
    try {
        if ($driver === 'mysql') {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $c['db_name'])) { return ['ok' => false, 'error' => 'db_name in inc/config.php may only contain letters, numbers and underscore.']; }
            $root = sd_pdo(false);
            $root->exec('CREATE DATABASE IF NOT EXISTS `' . $c['db_name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }
        $pdo = sd_pdo();
        if (sd_is_installed($pdo)) { return ['ok' => false, 'error' => 'The system is already set up. Log in as the owner instead.']; }
        sd_run_sql_file($pdo, $driver === 'sqlite' ? __DIR__ . '/../tools/schema_sqlite.sql' : __DIR__ . '/../database/schema.sql');
        $count = (int) $pdo->query('SELECT COUNT(*) FROM services')->fetchColumn();
        if ($count === 0) { sd_seed($pdo); }
        $r = sd_create_user($pdo, (string) $owner['username'], (string) $owner['fullName'], (string) $owner['password'], 'owner');
        return $r['ok'] ? ['ok' => true] : $r;
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'Database error: ' . $e->getMessage()
            . ' (Is MySQL running? Check db_user and db_pass in inc/config.php.)'];
    }
}
