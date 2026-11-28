<?php
declare(strict_types=1);

/**
 * Requirements, automated test cases and manual test cases (single source of truth).
 * Used by tools/run_tests.php (command line) and by the admin "Tests & Traceability" tab.
 * Tests run on a throw-away SQLite file, so real bookings and stock are never touched.
 */

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/logic.php';
require_once __DIR__ . '/../inc/install.php';

const SD_REQUIREMENTS = [
    ['id' => 'REQ-01', 'text' => 'Show business information and offers', 'screen' => 'Home, Services', 'component' => 'Customer views', 'code' => 'app.js viewHome(), viewServices(); logic.php sd_services()'],
    ['id' => 'REQ-02', 'text' => 'Show live stock status for every service', 'screen' => 'Services, Booking form', 'component' => 'Inventory logic', 'code' => 'logic.php sd_stock_status(), sd_services()'],
    ['id' => 'REQ-03', 'text' => 'Collect and validate basic customer information', 'screen' => 'Booking form', 'component' => 'Validation', 'code' => 'logic.php sd_validate_booking()'],
    ['id' => 'REQ-04', 'text' => 'Online booking form (service and quantity)', 'screen' => 'Booking form', 'component' => 'Booking logic', 'code' => 'api.php book; logic.php sd_place_booking()'],
    ['id' => 'REQ-05', 'text' => 'Choose an available date and time slot', 'screen' => 'Booking form (slots)', 'component' => 'Schedule logic', 'code' => 'logic.php sd_slot_availability(), sd_slots_taken()'],
    ['id' => 'REQ-06', 'text' => 'Booking confirmation with reference code', 'screen' => 'Confirmation page', 'component' => 'Booking logic', 'code' => 'app.js showConfirmation(); logic.php sd_gen_ref()'],
    ['id' => 'REQ-07', 'text' => 'Customer can view and cancel their own bookings', 'screen' => 'My Bookings', 'component' => 'Booking lookup', 'code' => 'logic.php sd_find_bookings(), sd_customer_cancel()'],
    ['id' => 'REQ-08', 'text' => 'Owner and staff can confirm, update or cancel bookings', 'screen' => 'Admin > Bookings', 'component' => 'Status workflow', 'code' => 'logic.php sd_set_status(), sd_delete_booking()'],
    ['id' => 'REQ-09', 'text' => 'Owner and staff can add, edit or delete offers and change stock', 'screen' => 'Admin > Inventory', 'component' => 'Service management', 'code' => 'logic.php sd_save_service(), sd_set_stock(), sd_adjust_stock(), sd_remove_service()'],
    ['id' => 'REQ-10', 'text' => 'Manage booking schedules (time slots, capacity, closed dates)', 'screen' => 'Admin > Schedule', 'component' => 'Schedule settings', 'code' => 'logic.php sd_add_slot(), sd_save_max_per_slot(), sd_block_date()'],
    ['id' => 'REQ-11', 'text' => 'Inventory control: block out-of-stock, deduct and restore stock', 'screen' => 'Booking form, Admin', 'component' => 'Inventory logic', 'code' => 'logic.php sd_place_booking(), sd_set_status() (database transactions)'],
    ['id' => 'REQ-12', 'text' => 'Responsive layout for computer, tablet and phone', 'screen' => 'All pages', 'component' => 'CSS media queries', 'code' => 'styles.css (@media)'],
    ['id' => 'REQ-13', 'text' => 'Customer, service and booking data stored in a MySQL database', 'screen' => 'All pages', 'component' => 'Database', 'code' => 'database/schema.sql; inc/db.php; inc/install.php'],
    ['id' => 'REQ-14', 'text' => 'Only the owner and trusted staff can open the admin area (login, roles, lock after failed attempts)', 'screen' => 'Admin login, Admin > Staff', 'component' => 'Authentication', 'code' => 'logic.php sd_login(), sd_create_user(), sd_delete_user(); api.php role checks'],
    ['id' => 'REQ-15', 'text' => 'Secure handling of passwords and input (hashed passwords, prepared statements, validation)', 'screen' => 'All forms', 'component' => 'Security', 'code' => 'password_hash() in logic.php; PDO prepared statements; CSRF token in api.php'],
];

const SD_MANUAL_TESTS = [
    ['id' => 'MT-01', 'req' => ['REQ-12'], 'name' => 'Responsive layout', 'steps' => 'Narrow the browser to phone width (about 375 px). The menu becomes the ☰ button and no page scrolls sideways.'],
    ['id' => 'MT-02', 'req' => ['REQ-13'], 'name' => 'Data survives a restart', 'steps' => 'Make a booking, stop and start Apache and MySQL (or the PHP server), then open My Bookings with the same email. The booking is still listed.'],
    ['id' => 'MT-03', 'req' => ['REQ-10'], 'name' => 'Closed date on the booking page', 'steps' => 'Admin > Schedule: block a date. On the Booking form pick that date: the "closed" message appears and no slots show.'],
    ['id' => 'MT-04', 'req' => ['REQ-14'], 'name' => 'Staff role limits', 'steps' => 'Owner adds a staff account. Log in as that staff member: there is no Staff tab and no delete buttons for bookings or services. A visitor who is not logged in sees only the login form on the Admin page.'],
    ['id' => 'MT-05', 'req' => ['REQ-13', 'REQ-14'], 'name' => 'Clean-machine setup', 'steps' => 'On a computer that has never run the project, follow README.md section 4 from the start. Setup page creates the owner account and the demo opens.'],
];

/* ------------------------------------------------------------ test helpers */

// The tests use their own fixed items, so changing the demo menu or its prices never breaks them.
const SD_FIX_A = 'Test Item A'; // price 100, stock 20 (well stocked)
const SD_FIX_B = 'Test Item B'; // price 200, stock 4  (low stock)
const SD_FIX_C = 'Test Item C'; // price 300, stock 0  (out of stock)

function sd_assert($cond, string $msg): void
{
    if (!$cond) { throw new RuntimeException($msg); }
}

/** Fresh SQLite database file with the schema, the demo time slots and three fixed test items. Returns [pdo, path]. */
function sd_test_db(): array
{
    $path = tempnam(sys_get_temp_dir(), 'sdtest');
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    sd_run_sql_file($pdo, __DIR__ . '/schema_sqlite.sql');
    sd_seed_schedule($pdo);
    $ins = $pdo->prepare('INSERT INTO services (name, emoji, description, price, stock, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)');
    foreach ([[SD_FIX_A, 100, 20], [SD_FIX_B, 200, 4], [SD_FIX_C, 300, 0]] as $f) {
        $ins->execute([$f[0], '🧪', 'Test item', $f[1], $f[2], sd_now()]);
    }
    return [$pdo, $path];
}

function sd_test_service(PDO $pdo, string $name): int
{
    $st = $pdo->prepare('SELECT id FROM services WHERE name = ?');
    $st->execute([$name]);
    return (int) $st->fetchColumn();
}

function sd_test_stock(PDO $pdo, string $name): int
{
    $st = $pdo->prepare('SELECT stock FROM services WHERE name = ?');
    $st->execute([$name]);
    return (int) $st->fetchColumn();
}

function sd_test_booking(PDO $pdo, array $over = []): array
{
    return sd_place_booking($pdo, array_merge([
        'name' => 'Test User', 'phone' => '09171234567', 'email' => 'test@example.com',
        'serviceId' => sd_test_service($pdo, SD_FIX_A), 'qty' => 1,
        'date' => date('Y-m-d', strtotime('+3 days')), 'time' => '09:00 AM', 'notes' => '',
    ], $over));
}

/** All automated test cases: id, requirements covered, name and the check itself. */
function sd_tests(): array
{
    return [
        ['id' => 'TC-01', 'req' => ['REQ-01'], 'name' => 'Services list has names and prices', 'run' => function (PDO $pdo, string $path) {
            $pdo->exec('DELETE FROM services'); // remove the test items, then load the real demo menu
            sd_seed_services($pdo);
            $list = sd_services($pdo);
            sd_assert(count($list) >= 1, 'no services found');
            foreach ($list as $s) { sd_assert($s['name'] !== '' && $s['price'] > 0 && $s['stock'] >= 0, 'a service has no name, price or stock'); }
        }],
        ['id' => 'TC-02', 'req' => ['REQ-02'], 'name' => 'Stock status: in stock, low stock, out of stock', 'run' => function () {
            sd_assert(sd_stock_status(20, 5) === 'in', '20 should be "in"');
            sd_assert(sd_stock_status(5, 5) === 'low' && sd_stock_status(1, 5) === 'low', '1 to 5 should be "low"');
            sd_assert(sd_stock_status(0, 5) === 'out', '0 should be "out"');
        }],
        ['id' => 'TC-03', 'req' => ['REQ-03'], 'name' => 'Invalid name, phone and email are rejected', 'run' => function (PDO $pdo) {
            $r = sd_test_booking($pdo, ['name' => '', 'phone' => 'abc', 'email' => 'bad']);
            sd_assert(!$r['ok'] && isset($r['errors']['name'], $r['errors']['phone'], $r['errors']['email']), 'expected errors for name, phone and email');
        }],
        ['id' => 'TC-04', 'req' => ['REQ-04', 'REQ-06'], 'name' => 'Valid booking is saved with a reference code', 'run' => function (PDO $pdo) {
            $r = sd_test_booking($pdo);
            sd_assert($r['ok'], 'booking should succeed');
            sd_assert((bool) preg_match('/^SD-[A-Z0-9]{6}$/', $r['booking']['ref']), 'bad reference code');
            sd_assert($r['booking']['status'] === 'pending', 'booking should start as pending');
            sd_assert((int) $pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn() === 1, 'booking should be saved');
        }],
        ['id' => 'TC-05', 'req' => ['REQ-11'], 'name' => 'Booking deducts stock', 'run' => function (PDO $pdo) {
            sd_test_booking($pdo, ['qty' => 3]);
            sd_assert(sd_test_stock($pdo, SD_FIX_A) === 17, 'stock should be 17');
        }],
        ['id' => 'TC-06', 'req' => ['REQ-11'], 'name' => 'Quantity above remaining stock is rejected', 'run' => function (PDO $pdo) {
            $r = sd_test_booking($pdo, ['serviceId' => sd_test_service($pdo, SD_FIX_B), 'qty' => 5]);
            sd_assert(!$r['ok'] && isset($r['errors']['qty']), 'should be rejected with a qty error');
            sd_assert(sd_test_stock($pdo, SD_FIX_B) === 4, 'stock must stay at 4');
        }],
        ['id' => 'TC-07', 'req' => ['REQ-11'], 'name' => 'Out-of-stock item cannot be booked', 'run' => function (PDO $pdo) {
            $r = sd_test_booking($pdo, ['serviceId' => sd_test_service($pdo, SD_FIX_C)]);
            sd_assert(!$r['ok'] && isset($r['errors']['qty']), 'out-of-stock booking should be rejected');
            sd_assert((int) $pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn() === 0, 'no booking should be saved');
        }],
        ['id' => 'TC-08', 'req' => ['REQ-05', 'REQ-10'], 'name' => 'A full time slot cannot be booked again', 'run' => function (PDO $pdo) {
            for ($i = 0; $i < sd_max_per_slot($pdo); $i++) { sd_assert(sd_test_booking($pdo)['ok'], 'booking ' . ($i + 1) . ' should succeed'); }
            $r = sd_test_booking($pdo);
            sd_assert(!$r['ok'] && isset($r['errors']['time']), 'extra booking should be rejected for the slot');
            $av = sd_slot_availability($pdo, date('Y-m-d', strtotime('+3 days')));
            sd_assert($av['slots'][0]['left'] === 0 && $av['slots'][1]['left'] === 3, 'availability counts are wrong');
        }],
        ['id' => 'TC-09', 'req' => ['REQ-05'], 'name' => 'Past dates are rejected', 'run' => function (PDO $pdo) {
            $r = sd_test_booking($pdo, ['date' => date('Y-m-d', strtotime('-1 day'))]);
            sd_assert(!$r['ok'] && isset($r['errors']['date']), 'past date should be rejected');
        }],
        ['id' => 'TC-10', 'req' => ['REQ-10'], 'name' => 'Closed (blocked) dates are rejected', 'run' => function (PDO $pdo) {
            $d = date('Y-m-d', strtotime('+5 days'));
            sd_assert(sd_block_date($pdo, $d)['ok'], 'blocking a date should work');
            $r = sd_test_booking($pdo, ['date' => $d]);
            sd_assert(!$r['ok'] && isset($r['errors']['date']), 'blocked date should be rejected');
            sd_assert(sd_slot_availability($pdo, $d)['closed'] === true, 'availability should say closed');
        }],
        ['id' => 'TC-11', 'req' => ['REQ-08', 'REQ-11'], 'name' => 'Cancelling a booking returns the stock', 'run' => function (PDO $pdo) {
            $b = sd_test_booking($pdo, ['qty' => 4])['booking'];
            sd_assert(sd_test_stock($pdo, SD_FIX_A) === 16, 'stock should be 16 after booking');
            sd_assert(sd_set_status($pdo, $b['ref'], 'cancelled')['ok'], 'cancel should succeed');
            sd_assert(sd_test_stock($pdo, SD_FIX_A) === 20, 'stock should be back to 20');
        }],
        ['id' => 'TC-12', 'req' => ['REQ-08', 'REQ-11'], 'name' => 'A cancelled booking cannot be restored without enough stock', 'run' => function (PDO $pdo) {
            $svc = sd_test_service($pdo, SD_FIX_B);
            $a = sd_test_booking($pdo, ['serviceId' => $svc, 'qty' => 4])['booking'];
            sd_set_status($pdo, $a['ref'], 'cancelled');
            sd_assert(sd_test_booking($pdo, ['serviceId' => $svc, 'qty' => 4, 'time' => '11:00 AM'])['ok'], 'second booking should succeed');
            $r = sd_set_status($pdo, $a['ref'], 'confirmed');
            sd_assert(!$r['ok'], 'restore should be refused');
            sd_assert(sd_get_booking($pdo, $a['ref'])['status'] === 'cancelled', 'booking should stay cancelled');
        }],
        ['id' => 'TC-13', 'req' => ['REQ-08'], 'name' => 'Confirming a booking changes status and keeps stock', 'run' => function (PDO $pdo) {
            $b = sd_test_booking($pdo, ['qty' => 2])['booking'];
            sd_assert(sd_set_status($pdo, $b['ref'], 'confirmed')['ok'], 'confirm should succeed');
            sd_assert(sd_get_booking($pdo, $b['ref'])['status'] === 'confirmed' && sd_test_stock($pdo, SD_FIX_A) === 18, 'status or stock is wrong');
        }],
        ['id' => 'TC-14', 'req' => ['REQ-07'], 'name' => 'Customer finds and cancels own bookings (email not case sensitive)', 'run' => function (PDO $pdo) {
            $b = sd_test_booking($pdo)['booking'];
            sd_assert(count(sd_find_bookings($pdo, 'TEST@Example.com')) === 1, 'should find 1 booking');
            sd_assert(count(sd_find_bookings($pdo, 'test@example.com', strtolower($b['ref']))) === 1, 'should find it by reference too');
            sd_assert(count(sd_find_bookings($pdo, 'other@example.com')) === 0, 'other email should find nothing');
            sd_assert(!sd_customer_cancel($pdo, $b['ref'], 'other@example.com')['ok'], 'a different email must not cancel it');
            sd_assert(sd_customer_cancel($pdo, $b['ref'], 'test@example.com')['ok'], 'the owner of the booking can cancel it');
        }],
        ['id' => 'TC-15', 'req' => ['REQ-09'], 'name' => 'Admin can add, edit and delete a service', 'run' => function (PDO $pdo) {
            $add = sd_save_service($pdo, ['name' => 'New Item', 'price' => 100, 'stock' => 5]);
            sd_assert($add['ok'] && sd_service($pdo, $add['id']), 'add failed');
            sd_assert(sd_save_service($pdo, ['name' => 'New Item', 'price' => 120, 'stock' => 9], $add['id'])['ok'] && (int) sd_service($pdo, $add['id'])['stock'] === 9, 'edit failed');
            sd_assert(!sd_save_service($pdo, ['name' => 'X', 'price' => -1, 'stock' => 1])['ok'], 'invalid service should be rejected');
            $b = sd_test_booking($pdo, ['serviceId' => $add['id']])['booking'];
            sd_assert(!sd_remove_service($pdo, $add['id'])['ok'], 'delete should be blocked while a booking is active');
            sd_set_status($pdo, $b['ref'], 'cancelled');
            sd_assert(sd_remove_service($pdo, $add['id'])['ok'] && !sd_service($pdo, $add['id']), 'delete failed');
        }],
        ['id' => 'TC-16', 'req' => ['REQ-06'], 'name' => 'Reference codes are unique and avoid look-alike characters', 'run' => function (PDO $pdo) {
            $seen = [];
            for ($i = 0; $i < 2000; $i++) {
                $ref = sd_gen_ref($pdo);
                sd_assert(!isset($seen[$ref]), 'duplicate ref ' . $ref);
                sd_assert((bool) preg_match('/^SD-[A-HJ-NP-Z2-9]{6}$/', $ref), 'bad characters in ' . $ref);
                $seen[$ref] = true;
            }
        }],
        ['id' => 'TC-17', 'req' => ['REQ-13'], 'name' => 'One customer record per email address', 'run' => function (PDO $pdo) {
            sd_test_booking($pdo);
            sd_test_booking($pdo, ['name' => 'Test User Updated', 'time' => '11:00 AM']);
            sd_assert((int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn() === 1, 'the same email should reuse one customer row');
            sd_assert($pdo->query('SELECT full_name FROM customers')->fetchColumn() === 'Test User Updated', 'customer name should be updated');
        }],
        ['id' => 'TC-18', 'req' => ['REQ-13'], 'name' => 'Saved data is still there on a new connection', 'run' => function (PDO $pdo, string $path) {
            $ref = sd_test_booking($pdo)['booking']['ref'];
            $second = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            sd_assert(sd_get_booking($second, $ref) !== null, 'booking not found on a new connection');
        }],
        ['id' => 'TC-19', 'req' => ['REQ-14'], 'name' => 'Login accepts the right password and rejects the wrong one', 'run' => function (PDO $pdo) {
            sd_assert(sd_create_user($pdo, 'owner1', 'The Owner', 'correct-horse', 'owner')['ok'], 'create owner failed');
            sd_assert(sd_login($pdo, 'OWNER1', 'correct-horse')['ok'], 'correct login should work (username not case sensitive)');
            sd_assert(!sd_login($pdo, 'owner1', 'wrong-password')['ok'], 'wrong password should fail');
            sd_assert(!sd_login($pdo, 'nobody', 'correct-horse')['ok'], 'unknown user should fail');
            sd_assert(!sd_create_user($pdo, 'owner1', 'Dup', 'another-pass')['ok'], 'duplicate username should be rejected');
            sd_assert(!sd_create_user($pdo, 'short', 'Short Pass', '1234567')['ok'], 'short password should be rejected');
        }],
        ['id' => 'TC-20', 'req' => ['REQ-14'], 'name' => 'Account is locked after 5 wrong passwords', 'run' => function (PDO $pdo) {
            sd_create_user($pdo, 'staff1', 'Staff One', 'staff-pass-1');
            for ($i = 0; $i < SD_MAX_FAILED; $i++) { sd_login($pdo, 'staff1', 'nope'); }
            $r = sd_login($pdo, 'staff1', 'staff-pass-1');
            sd_assert(!$r['ok'] && str_contains($r['error'], 'Too many'), 'even the right password must be refused while locked');
        }],
        ['id' => 'TC-21', 'req' => ['REQ-15'], 'name' => 'Passwords are stored as hashes, not plain text', 'run' => function (PDO $pdo) {
            sd_create_user($pdo, 'staff2', 'Staff Two', 'plain-secret-9');
            $hash = (string) $pdo->query("SELECT password_hash FROM users WHERE username = 'staff2'")->fetchColumn();
            sd_assert($hash !== 'plain-secret-9' && !str_contains($hash, 'plain-secret'), 'password is stored in plain text');
            sd_assert(password_verify('plain-secret-9', $hash), 'hash does not match the password');
        }],
        ['id' => 'TC-22', 'req' => ['REQ-14'], 'name' => 'Cannot delete your own account or the last owner', 'run' => function (PDO $pdo) {
            $o = sd_create_user($pdo, 'owner1', 'The Owner', 'owner-pass-1', 'owner')['id'];
            $s = sd_create_user($pdo, 'staff3', 'Staff Three', 'staff-pass-3')['id'];
            sd_assert(!sd_delete_user($pdo, $o, $o)['ok'], 'owner must not delete self');
            sd_assert(!sd_delete_user($pdo, $o, $s)['ok'], 'the last owner must not be deleted');
            sd_assert(sd_delete_user($pdo, $s, $o)['ok'], 'owner should be able to delete staff');
        }],
        ['id' => 'TC-23', 'req' => ['REQ-11', 'REQ-10'], 'name' => 'A cancelled booking cannot be restored into a slot that is now full', 'run' => function (PDO $pdo) {
            $first = sd_test_booking($pdo)['booking'];
            sd_set_status($pdo, $first['ref'], 'cancelled');
            for ($i = 0; $i < sd_max_per_slot($pdo); $i++) { sd_test_booking($pdo); }
            $r = sd_set_status($pdo, $first['ref'], 'pending');
            sd_assert(!$r['ok'], 'restore into a full slot should be refused');
        }],
        ['id' => 'TC-24', 'req' => ['REQ-15'], 'name' => 'Text that looks like SQL is saved as plain text and the database is unharmed', 'run' => function (PDO $pdo) {
            $evil = "Robert'); DROP TABLE bookings;--";
            $r = sd_test_booking($pdo, ['name' => $evil, 'notes' => "' OR '1'='1"]);
            sd_assert($r['ok'] && $r['booking']['name'] === $evil, 'the text should be stored exactly as typed');
            sd_assert((int) $pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn() === 1, 'the bookings table must still exist');
            sd_assert(count(sd_find_bookings($pdo, "x' OR '1'='1")) === 0, 'a trick email must find nothing');
        }],
        ['id' => 'TC-25', 'req' => ['REQ-09', 'REQ-11'], 'name' => 'Stock +/- and exact values never go below zero', 'run' => function (PDO $pdo) {
            $id = sd_test_service($pdo, SD_FIX_C); // stock 0
            sd_assert(sd_adjust_stock($pdo, $id, -1)['stock'] === 0, 'stock must stay at 0');
            sd_assert(sd_adjust_stock($pdo, $id, 1)['stock'] === 1, 'stock should be 1');
            sd_assert(sd_set_stock($pdo, $id, 12)['ok'] && sd_test_stock($pdo, SD_FIX_C) === 12, 'set stock failed');
            sd_assert(!sd_set_stock($pdo, $id, -3)['ok'] && !sd_set_stock($pdo, $id, 'abc')['ok'], 'invalid stock should be rejected');
        }],
        ['id' => 'TC-26', 'req' => ['REQ-10'], 'name' => 'Admin can add and remove time slots and change capacity', 'run' => function (PDO $pdo) {
            sd_assert(sd_add_slot($pdo, '07:00 PM')['ok'] && in_array('07:00 PM', sd_slots($pdo), true), 'add slot failed');
            sd_assert(!sd_add_slot($pdo, '07:00 PM')['ok'], 'duplicate slot should be rejected');
            sd_assert(sd_remove_slot($pdo, '07:00 PM')['ok'] && !in_array('07:00 PM', sd_slots($pdo), true), 'remove slot failed');
            sd_assert(sd_save_max_per_slot($pdo, 5)['ok'] && sd_max_per_slot($pdo) === 5, 'capacity not saved');
            sd_assert(!sd_save_max_per_slot($pdo, 0)['ok'], 'capacity of 0 should be rejected');
        }],
    ];
}

/** Run every automated test on its own fresh SQLite file. Returns a list of [id, pass, detail]. */
function sd_run_tests(): array
{
    $results = [];
    foreach (sd_tests() as $t) {
        [$pdo, $path] = sd_test_db();
        $pass = true;
        $detail = '';
        try {
            ($t['run'])($pdo, $path);
        } catch (Throwable $e) {
            $pass = false;
            $detail = $e->getMessage();
        }
        $pdo = null;
        @unlink($path);
        $results[] = ['id' => $t['id'], 'pass' => $pass, 'detail' => $detail];
    }
    return $results;
}

/** Public description of the tests (without the code) for the admin tab. */
function sd_test_catalog(): array
{
    return array_map(fn($t) => ['id' => $t['id'], 'req' => $t['req'], 'name' => $t['name']], sd_tests());
}
