<?php
declare(strict_types=1);

/**
 * JSON API used by the website (app.js).  Usage: api.php?action=NAME
 * Public:  state, slots, book, lookup, cancel, login, logout
 * Staff:   admin/*   (owner and staff)
 * Owner:   owner/*   (owner only)
 * Every POST must send the X-CSRF-Token header that api.php?action=state returned.
 */

require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/logic.php';

session_name('sd_session');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
session_start();
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $code = 400, array $extra = []): never
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $message] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Turn a logic-layer result into a response. */
function reply(array $r, array $extra = []): never
{
    if (!($r['ok'] ?? false)) {
        if (isset($r['errors'])) { fail('Please fix the highlighted fields.', 422, ['errors' => $r['errors']]); }
        fail((string) ($r['error'] ?? 'Request failed.'), 422);
    }
    unset($r['ok']);
    out($r + $extra);
}

$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$getActions = ['state', 'slots', 'admin/bookings', 'admin/quality', 'owner/users'];
if (in_array($action, $getActions, true) ? $method !== 'GET' : $method !== 'POST') { fail('Wrong request method.', 405); }

$body = [];
if ($method === 'POST') {
    $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals($_SESSION['csrf'], $sent)) { fail('Your session expired. Please try again.', 403, ['code' => 'csrf']); }
    $raw = file_get_contents('php://input');
    $body = $raw === '' || $raw === false ? [] : json_decode($raw, true);
    if (!is_array($body)) { fail('Request body must be JSON.', 400); }
}

try {
    $pdo = sd_pdo();
    $cfg = sd_config();
    $low = (int) ($cfg['low_stock'] ?? 5);

    // The logged-in account is re-read from the database on every request, so a deleted account loses access immediately.
    $me = null;
    if (!empty($_SESSION['uid'])) {
        $row = sd_get_user($pdo, (int) $_SESSION['uid']);
        if ($row) { $me = sd_user_out($row); } else { unset($_SESSION['uid']); }
    }
    $needStaff = function () use (&$me) { if (!$me) { fail('Please log in.', 401); } };
    $needOwner = function () use (&$me) {
        if (!$me) { fail('Please log in.', 401); }
        if ($me['role'] !== 'owner') { fail('Only the owner can do this.', 403); }
    };
    $str = fn(string $k): string => (string) ($body[$k] ?? '');

    switch ($action) {
        /* ---- public ---- */
        case 'state':
            out([
                'services' => sd_services($pdo, $low), 'slots' => sd_slots($pdo), 'maxPerSlot' => sd_max_per_slot($pdo),
                'blockedDates' => sd_blocked_dates($pdo), 'lowStock' => $low, 'today' => sd_today(),
                'me' => $me, 'csrf' => $_SESSION['csrf'],
            ]);
        case 'slots':
            reply(sd_slot_availability($pdo, (string) ($_GET['date'] ?? '')));
        case 'book':
            reply(sd_place_booking($pdo, $body));
        case 'lookup':
            out(['bookings' => sd_find_bookings($pdo, $str('email'), $str('ref'))]);
        case 'cancel':
            reply(sd_customer_cancel($pdo, $str('ref'), $str('email')));

        /* ---- login ---- */
        case 'login':
            $r = sd_login($pdo, $str('username'), $str('password'));
            if (!$r['ok']) { fail($r['error'], 401); }
            session_regenerate_id(true);
            $_SESSION['uid'] = $r['user']['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            out(['me' => $r['user'], 'csrf' => $_SESSION['csrf']]);
        case 'logout':
            unset($_SESSION['uid']);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            out(['csrf' => $_SESSION['csrf']]);
        case 'account/password':
            $needStaff();
            reply(sd_change_own_password($pdo, $me['id'], $str('current'), $str('new')));

        /* ---- owner and staff ---- */
        case 'admin/bookings':
            $needStaff();
            out(['bookings' => sd_admin_bookings($pdo)]);
        case 'admin/booking_status':
            $needStaff();
            reply(sd_set_status($pdo, $str('ref'), $str('status')));
        case 'admin/service_save':
            $needStaff();
            $id = isset($body['id']) && $body['id'] !== '' ? (int) $body['id'] : null;
            reply(sd_save_service($pdo, $body, $id));
        case 'admin/service_stock':
            $needStaff();
            if (isset($body['delta'])) { reply(sd_adjust_stock($pdo, (int) ($body['id'] ?? 0), (int) $body['delta'])); }
            reply(sd_set_stock($pdo, (int) ($body['id'] ?? 0), $body['stock'] ?? null));
        case 'admin/slot_add':
            $needStaff();
            reply(sd_add_slot($pdo, $str('label')));
        case 'admin/slot_remove':
            $needStaff();
            reply(sd_remove_slot($pdo, $str('label')));
        case 'admin/capacity':
            $needStaff();
            reply(sd_save_max_per_slot($pdo, $body['maxPerSlot'] ?? null));
        case 'admin/block_add':
            $needStaff();
            reply(sd_block_date($pdo, $str('date')));
        case 'admin/block_remove':
            $needStaff();
            reply(sd_unblock_date($pdo, $str('date')));
        case 'admin/quality':
            $needStaff();
            out(['requirements' => SD_REQUIREMENTS_SAFE(), 'tests' => SD_TESTS_SAFE(), 'manual' => SD_MANUAL_SAFE(), 'sqlite' => extension_loaded('pdo_sqlite')]);
        case 'admin/run_tests':
            $needStaff();
            if (!extension_loaded('pdo_sqlite')) { fail('The pdo_sqlite PHP extension is needed to run the tests here. Run "php tools/run_tests.php" instead.', 501); }
            require_once __DIR__ . '/tools/tests_lib.php';
            out(['results' => sd_run_tests(), 'when' => date('Y-m-d H:i:s')]);

        /* ---- owner only ---- */
        case 'admin/booking_delete':
            $needOwner();
            reply(sd_delete_booking($pdo, $str('ref')));
        case 'admin/service_delete':
            $needOwner();
            reply(sd_remove_service($pdo, (int) ($body['id'] ?? 0)));
        case 'owner/users':
            $needOwner();
            out(['users' => sd_list_users($pdo)]);
        case 'owner/user_add':
            $needOwner();
            reply(sd_create_user($pdo, $str('username'), $str('fullName'), $str('password'), 'staff'));
        case 'owner/user_delete':
            $needOwner();
            reply(sd_delete_user($pdo, (int) ($body['id'] ?? 0), $me['id']));
        case 'owner/user_password':
            $needOwner();
            reply(sd_set_password($pdo, (int) ($body['id'] ?? 0), $str('password')));
        case 'owner/reset_demo':
            $needOwner();
            reply(sd_reset_demo($pdo));
        case 'owner/load_sample':
            $needOwner();
            reply(sd_load_sample($pdo));

        default:
            fail('Unknown action.', 404);
    }
} catch (PDOException $e) {
    error_log('[spam-deliver] ' . $e->getMessage());
    $debug = !empty(sd_config()['debug']);
    // 1049 = unknown database, 2002 = cannot connect, 42S02 = table missing
    fail('The database is not ready. Make sure MySQL is running and run setup.php once.', 503, ['setup' => true] + ($debug ? ['detail' => $e->getMessage()] : []));
} catch (Throwable $e) {
    error_log('[spam-deliver] ' . $e->getMessage());
    fail('Something went wrong on the server.' . (!empty(sd_config()['debug']) ? ' ' . $e->getMessage() : ''), 500);
}

/* Requirement and test lists for the admin "Tests & Traceability" tab (loaded only when asked for). */
function SD_REQUIREMENTS_SAFE(): array { require_once __DIR__ . '/tools/tests_lib.php'; return SD_REQUIREMENTS; }
function SD_MANUAL_SAFE(): array { require_once __DIR__ . '/tools/tests_lib.php'; return SD_MANUAL_TESTS; }
function SD_TESTS_SAFE(): array { require_once __DIR__ . '/tools/tests_lib.php'; return sd_test_catalog(); }
