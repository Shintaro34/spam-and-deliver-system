<?php
declare(strict_types=1);

/**
 * Database connection helpers.
 * The real system uses MySQL / MariaDB (XAMPP). A SQLite driver exists only so
 * the automated tests can run on a laptop without a database server.
 */

/** Load the configuration (copies config.sample.php to config.php on first run). */
function sd_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $env = getenv('SD_CONFIG'); // lets the test runner point to a different config
        if ($env && is_file($env)) {
            $file = $env;
        } else {
            $file = __DIR__ . '/config.php';
            if (!is_file($file)) {
                @copy(__DIR__ . '/config.sample.php', $file);
                if (!is_file($file)) {
                    $file = __DIR__ . '/config.sample.php'; // folder not writable: use the sample directly
                }
            }
        }
        $cfg = require $file;
        date_default_timezone_set($cfg['timezone'] ?? 'Asia/Manila');
    }
    return $cfg;
}

/** Open a PDO connection. Pass false to connect to MySQL without choosing a database (used by setup). */
function sd_pdo(bool $withDb = true): PDO
{
    $c = sd_config();
    $driver = $c['db_driver'] ?? 'mysql';
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if ($driver === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['sqlite_path'], null, null, $opts);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        return $pdo;
    }
    $dsn = "mysql:host={$c['db_host']};port={$c['db_port']};"
         . ($withDb ? "dbname={$c['db_name']};" : '')
         . 'charset=utf8mb4';
    $opts[PDO::ATTR_EMULATE_PREPARES] = false;
    return new PDO($dsn, $c['db_user'], $c['db_pass'], $opts);
}

/** " FOR UPDATE" on MySQL (locks the row inside a transaction), nothing on SQLite. */
function sd_lock(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/**
 * Run $fn inside a transaction. Commit if it returns ['ok' => true], otherwise roll back.
 * A deadlock (rare, two customers booking the same item at the same moment) is retried once.
 */
function sd_tx(PDO $pdo, callable $fn): array
{
    for ($attempt = 1; ; $attempt++) {
        $pdo->beginTransaction();
        try {
            $res = $fn();
            if (($res['ok'] ?? false) === true) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
            return $res;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $deadlock = $e instanceof PDOException && (string) $e->getCode() === '40001';
            if ($deadlock && $attempt < 2) {
                continue;
            }
            throw $e;
        }
    }
}
