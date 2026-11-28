<?php
declare(strict_types=1);

/**
 * Business logic for Spam & Deliver (no HTML, no HTTP code, so it can be tested).
 * Every function takes the PDO connection first. All SQL uses prepared statements.
 * Requirement IDs (REQ-xx) match README.md and the traceability matrix.
 */

const SD_STATUSES = ['pending', 'confirmed', 'cancelled'];
const SD_PHONE_RE = '/^[0-9+\-\s()]{7,15}$/';

/* ------------------------------------------------------------------ helpers */

function sd_now(): string { return date('Y-m-d H:i:s'); }
function sd_today(): string { return date('Y-m-d'); }

function sd_valid_date(string $d): bool
{
    return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
}

function sd_setting(PDO $pdo, string $key, string $default): string
{
    $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string) $v;
}

function sd_set_setting(PDO $pdo, string $key, string $value): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE setting_key = ?');
    $st->execute([$key]);
    if ((int) $st->fetchColumn() > 0) {
        $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$value, $key]);
    } else {
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }
}

function sd_max_per_slot(PDO $pdo): int { return max(1, (int) sd_setting($pdo, 'max_per_slot', '3')); }

/** REQ-02: stock status word used by the website: in / low / out. */
function sd_stock_status(int $stock, int $lowLimit): string
{
    if ($stock <= 0) { return 'out'; }
    return $stock <= $lowLimit ? 'low' : 'in';
}

function sd_gen_ref(PDO $pdo): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no look-alike characters (0/O, 1/I)
    do {
        $ref = 'SD-';
        for ($i = 0; $i < 6; $i++) { $ref .= $chars[random_int(0, strlen($chars) - 1)]; }
        $st = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE ref = ?');
        $st->execute([$ref]);
    } while ((int) $st->fetchColumn() > 0);
    return $ref;
}

/* ----------------------------------------------------------------- services */

function sd_service_out(array $r, int $low): array
{
    return [
        'id' => (int) $r['id'], 'name' => $r['name'], 'emoji' => $r['emoji'], 'desc' => $r['description'],
        'price' => (float) $r['price'], 'stock' => (int) $r['stock'],
        'status' => sd_stock_status((int) $r['stock'], $low),
    ];
}

/** REQ-01, REQ-02: active services with live stock. */
function sd_services(PDO $pdo, int $low = 5): array
{
    $rows = $pdo->query('SELECT * FROM services WHERE is_active = 1 ORDER BY id')->fetchAll();
    return array_map(fn($r) => sd_service_out($r, $low), $rows);
}

function sd_service(PDO $pdo, int $id, bool $lock = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM services WHERE id = ? AND is_active = 1' . ($lock ? sd_lock($pdo) : ''));
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function sd_service_any(PDO $pdo, int $id, bool $lock = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM services WHERE id = ?' . ($lock ? sd_lock($pdo) : ''));
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** REQ-09: add (no id) or edit (id) a service. */
function sd_save_service(PDO $pdo, array $d, ?int $id = null): array
{
    $name = trim((string) ($d['name'] ?? ''));
    $price = $d['price'] ?? null;
    $stock = filter_var($d['stock'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    $emoji = trim((string) ($d['emoji'] ?? ''));
    $desc = trim((string) ($d['desc'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) { return ['ok' => false, 'error' => 'Service name must be 2 to 100 characters.']; }
    if (!is_numeric($price) || (float) $price < 0 || (float) $price > 10000000) { return ['ok' => false, 'error' => 'Enter a valid price.']; }
    if ($stock === false) { return ['ok' => false, 'error' => 'Stock must be a whole number, 0 or more.']; }
    if (mb_strlen($emoji) > 8) { return ['ok' => false, 'error' => 'Icon is too long. Use one emoji.']; }
    if (mb_strlen($desc) > 500) { return ['ok' => false, 'error' => 'Description is too long (500 characters max).']; }
    if ($emoji === '') { $emoji = '📦'; }

    if ($id !== null) {
        if (!sd_service($pdo, $id)) { return ['ok' => false, 'error' => 'Service not found.']; }
        $pdo->prepare('UPDATE services SET name = ?, emoji = ?, description = ?, price = ?, stock = ? WHERE id = ?')
            ->execute([$name, $emoji, $desc, (float) $price, $stock, $id]);
        return ['ok' => true, 'id' => $id];
    }
    $pdo->prepare('INSERT INTO services (name, emoji, description, price, stock, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)')
        ->execute([$name, $emoji, $desc, (float) $price, $stock, sd_now()]);
    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

/** REQ-09, REQ-11: set the stock to an exact number. */
function sd_set_stock(PDO $pdo, int $id, $stock): array
{
    $n = filter_var($stock, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    if ($n === false) { return ['ok' => false, 'error' => 'Stock must be a whole number, 0 or more.']; }
    return sd_tx($pdo, function () use ($pdo, $id, $n) {
        if (!sd_service($pdo, $id, true)) { return ['ok' => false, 'error' => 'Service not found.']; }
        $pdo->prepare('UPDATE services SET stock = ? WHERE id = ?')->execute([$n, $id]);
        return ['ok' => true, 'stock' => $n];
    });
}

/** REQ-11: add or remove stock (+1 / -1). Never goes below 0. */
function sd_adjust_stock(PDO $pdo, int $id, int $delta): array
{
    return sd_tx($pdo, function () use ($pdo, $id, $delta) {
        $s = sd_service($pdo, $id, true);
        if (!$s) { return ['ok' => false, 'error' => 'Service not found.']; }
        $new = max(0, (int) $s['stock'] + $delta);
        $pdo->prepare('UPDATE services SET stock = ? WHERE id = ?')->execute([$new, $id]);
        return ['ok' => true, 'stock' => $new];
    });
}

/** REQ-09: remove a service from the website. Blocked while it has active bookings. History is kept. */
function sd_remove_service(PDO $pdo, int $id): array
{
    $s = sd_service($pdo, $id);
    if (!$s) { return ['ok' => false, 'error' => 'Service not found.']; }
    $st = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE service_id = ? AND status <> 'cancelled'");
    $st->execute([$id]);
    if ((int) $st->fetchColumn() > 0) { return ['ok' => false, 'error' => 'Cannot delete: it has active bookings.']; }
    $pdo->prepare('UPDATE services SET is_active = 0 WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

/* ----------------------------------------------------------------- schedule */

function sd_slots(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SELECT label FROM time_slots ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN));
}

function sd_blocked_dates(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SELECT blocked_date FROM blocked_dates ORDER BY blocked_date')->fetchAll(PDO::FETCH_COLUMN));
}

function sd_slots_taken(PDO $pdo, string $date, string $label): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE booking_date = ? AND slot_label = ? AND status <> 'cancelled'");
    $st->execute([$date, $label]);
    return (int) $st->fetchColumn();
}

/** REQ-05: for one date, how many places are left in each time slot. */
function sd_slot_availability(PDO $pdo, string $date): array
{
    if (!sd_valid_date($date)) { return ['ok' => false, 'error' => 'Invalid date.']; }
    $max = sd_max_per_slot($pdo);
    if (in_array($date, sd_blocked_dates($pdo), true)) { return ['ok' => true, 'closed' => true, 'maxPerSlot' => $max, 'slots' => []]; }
    $st = $pdo->prepare("SELECT slot_label, COUNT(*) AS n FROM bookings WHERE booking_date = ? AND status <> 'cancelled' GROUP BY slot_label");
    $st->execute([$date]);
    $taken = [];
    foreach ($st->fetchAll() as $r) { $taken[$r['slot_label']] = (int) $r['n']; }
    $slots = [];
    foreach (sd_slots($pdo) as $label) {
        $t = $taken[$label] ?? 0;
        $slots[] = ['label' => $label, 'taken' => $t, 'left' => max(0, $max - $t)];
    }
    return ['ok' => true, 'closed' => false, 'maxPerSlot' => $max, 'slots' => $slots];
}

/** REQ-10: save how many bookings one time slot can take. */
function sd_save_max_per_slot(PDO $pdo, $n): array
{
    $v = filter_var($n, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    if ($v === false) { return ['ok' => false, 'error' => 'Enter a whole number from 1 to 500.']; }
    sd_set_setting($pdo, 'max_per_slot', (string) $v);
    return ['ok' => true];
}

function sd_add_slot(PDO $pdo, string $label): array
{
    $label = trim($label);
    if ($label === '' || mb_strlen($label) > 20) { return ['ok' => false, 'error' => 'Time slot must be 1 to 20 characters, e.g. 07:00 PM.']; }
    if (in_array($label, sd_slots($pdo), true)) { return ['ok' => false, 'error' => 'That time slot already exists.']; }
    $next = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM time_slots')->fetchColumn();
    $pdo->prepare('INSERT INTO time_slots (label, sort_order) VALUES (?, ?)')->execute([$label, $next]);
    return ['ok' => true];
}

function sd_remove_slot(PDO $pdo, string $label): array
{
    $pdo->prepare('DELETE FROM time_slots WHERE label = ?')->execute([$label]);
    return ['ok' => true];
}

function sd_block_date(PDO $pdo, string $date): array
{
    if (!sd_valid_date($date) || $date < sd_today()) { return ['ok' => false, 'error' => 'Choose a valid date that is not in the past.']; }
    if (!in_array($date, sd_blocked_dates($pdo), true)) {
        $pdo->prepare('INSERT INTO blocked_dates (blocked_date) VALUES (?)')->execute([$date]);
    }
    return ['ok' => true];
}

function sd_unblock_date(PDO $pdo, string $date): array
{
    $pdo->prepare('DELETE FROM blocked_dates WHERE blocked_date = ?')->execute([$date]);
    return ['ok' => true];
}

/* ----------------------------------------------------------------- bookings */

function sd_booking_out(array $r): array
{
    return [
        'ref' => $r['ref'], 'name' => $r['customer_name'], 'phone' => $r['phone'], 'email' => $r['email'],
        'serviceId' => (int) $r['service_id'], 'serviceName' => $r['service_name'], 'unitPrice' => (float) $r['unit_price'],
        'qty' => (int) $r['qty'], 'date' => (string) $r['booking_date'], 'time' => $r['slot_label'],
        'notes' => $r['notes'], 'status' => $r['status'], 'created' => (string) $r['created_at'],
        'total' => (float) $r['unit_price'] * (int) $r['qty'],
    ];
}

const SD_BOOKING_SELECT = 'SELECT b.*, c.full_name AS customer_name, c.phone, c.email, s.name AS service_name
    FROM bookings b JOIN customers c ON c.id = b.customer_id JOIN services s ON s.id = b.service_id';

function sd_get_booking(PDO $pdo, string $ref): ?array
{
    $st = $pdo->prepare(SD_BOOKING_SELECT . ' WHERE b.ref = ?');
    $st->execute([$ref]);
    $r = $st->fetch();
    return $r ? sd_booking_out($r) : null;
}

/** REQ-03, REQ-05: check the booking form data. Returns [field => message]; empty means valid. */
function sd_validate_booking(PDO $pdo, array $d): array
{
    $e = [];
    $name = trim((string) ($d['name'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) { $e['name'] = 'Please enter your name.'; }
    if (!preg_match(SD_PHONE_RE, trim((string) ($d['phone'] ?? '')))) { $e['phone'] = 'Enter a valid phone number.'; }
    $email = trim((string) ($d['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) { $e['email'] = 'Enter a valid email address.'; }
    $sid = filter_var($d['serviceId'] ?? null, FILTER_VALIDATE_INT);
    if ($sid === false || !sd_service($pdo, $sid)) { $e['service'] = 'Please choose a service.'; }
    if (filter_var($d['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]) === false) {
        $e['qty'] = 'Quantity must be a whole number, at least 1.';
    }
    $date = (string) ($d['date'] ?? '');
    if ($date === '') { $e['date'] = 'Please choose a date.'; }
    elseif (!sd_valid_date($date)) { $e['date'] = 'Please choose a valid date.'; }
    elseif ($date < sd_today()) { $e['date'] = 'Date cannot be in the past.'; }
    elseif (in_array($date, sd_blocked_dates($pdo), true)) { $e['date'] = 'We are closed on this date.'; }
    $time = (string) ($d['time'] ?? '');
    if ($time === '' || !in_array($time, sd_slots($pdo), true)) { $e['time'] = 'Please select a time slot.'; }
    if (mb_strlen((string) ($d['notes'] ?? '')) > 500) { $e['notes'] = 'Notes are too long (500 characters max).'; }
    return $e;
}

/** REQ-04, REQ-06, REQ-11: save a booking and reserve stock. Returns ['ok'=>true,'booking'=>…] or ['ok'=>false,'errors'=>…]. */
function sd_place_booking(PDO $pdo, array $d): array
{
    $errors = sd_validate_booking($pdo, $d);
    if ($errors) { return ['ok' => false, 'errors' => $errors]; }

    $sid = (int) $d['serviceId'];
    $qty = (int) $d['qty'];
    $date = (string) $d['date'];
    $time = (string) $d['time'];

    $res = sd_tx($pdo, function () use ($pdo, $d, $sid, $qty, $date, $time) {
        // Lock order is always: time slot, service. This keeps two customers from taking the last place or the last item together.
        $pdo->prepare('SELECT id FROM time_slots WHERE label = ?' . sd_lock($pdo))->execute([$time]);
        $svc = sd_service($pdo, $sid, true);
        if (!$svc) { return ['ok' => false, 'errors' => ['service' => 'Please choose a service.']]; }
        if ((int) $svc['stock'] < $qty) {
            return ['ok' => false, 'errors' => ['qty' => (int) $svc['stock'] <= 0
                ? 'Sorry, this item just went out of stock.'
                : 'Only ' . (int) $svc['stock'] . ' left in stock.']];
        }
        if (sd_slots_taken($pdo, $date, $time) >= sd_max_per_slot($pdo)) {
            return ['ok' => false, 'errors' => ['time' => 'That slot was just taken. Pick another.']];
        }

        // One customer row per email address
        $email = trim((string) $d['email']);
        $find = $pdo->prepare('SELECT id FROM customers WHERE email = ?' . sd_lock($pdo));
        $find->execute([$email]);
        $cid = $find->fetchColumn();
        if ($cid === false) {
            try {
                $pdo->prepare('INSERT INTO customers (full_name, phone, email, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([trim((string) $d['name']), trim((string) $d['phone']), $email, sd_now()]);
                $cid = (int) $pdo->lastInsertId();
            } catch (PDOException $e) { // another request inserted the same email at the same moment
                $find->execute([$email]);
                $cid = $find->fetchColumn();
                if ($cid === false) { throw $e; }
            }
        } else {
            $pdo->prepare('UPDATE customers SET full_name = ?, phone = ? WHERE id = ?')
                ->execute([trim((string) $d['name']), trim((string) $d['phone']), (int) $cid]);
        }

        $pdo->prepare('UPDATE services SET stock = stock - ? WHERE id = ?')->execute([$qty, $sid]); // reserve stock
        $ref = sd_gen_ref($pdo);
        $pdo->prepare('INSERT INTO bookings (ref, customer_id, service_id, qty, unit_price, booking_date, slot_label, status, notes, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ref, (int) $cid, $sid, $qty, (float) $svc['price'], $date, $time, 'pending', trim((string) ($d['notes'] ?? '')), sd_now()]);
        return ['ok' => true, 'ref' => $ref];
    });

    if (!$res['ok']) { return $res; }
    return ['ok' => true, 'booking' => sd_get_booking($pdo, $res['ref'])];
}

/** REQ-07: a customer's bookings, found by email (and optionally the reference code). */
function sd_find_bookings(PDO $pdo, string $email, string $ref = ''): array
{
    $email = strtolower(trim($email));
    $ref = strtoupper(trim($ref));
    if ($email === '') { return []; }
    $sql = SD_BOOKING_SELECT . ' WHERE LOWER(c.email) = ?' . ($ref !== '' ? ' AND b.ref = ?' : '') . ' ORDER BY b.created_at DESC, b.id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($ref !== '' ? [$email, $ref] : [$email]);
    return array_map('sd_booking_out', $st->fetchAll());
}

/** REQ-08: every booking, newest first (admin and staff). */
function sd_admin_bookings(PDO $pdo): array
{
    return array_map('sd_booking_out', $pdo->query(SD_BOOKING_SELECT . ' ORDER BY b.created_at DESC, b.id DESC LIMIT 2000')->fetchAll());
}

/** REQ-08, REQ-11: change a booking's status. Cancelling returns stock. Restoring needs stock and a free slot. */
function sd_set_status(PDO $pdo, string $ref, string $status): array
{
    if (!in_array($status, SD_STATUSES, true)) { return ['ok' => false, 'error' => 'Unknown status.']; }
    $pre = sd_get_booking($pdo, $ref); // read first (outside the transaction) to learn which slot to lock
    if (!$pre) { return ['ok' => false, 'error' => 'Booking not found.']; }

    return sd_tx($pdo, function () use ($pdo, $ref, $status, $pre) {
        $pdo->prepare('SELECT id FROM time_slots WHERE label = ?' . sd_lock($pdo))->execute([$pre['time']]);
        $svc = sd_service_any($pdo, $pre['serviceId'], true);
        $st = $pdo->prepare('SELECT * FROM bookings WHERE ref = ?' . sd_lock($pdo));
        $st->execute([$ref]);
        $b = $st->fetch();
        if (!$b) { return ['ok' => false, 'error' => 'Booking not found.']; }
        if ($b['status'] === $status) { return ['ok' => true]; }

        $wasActive = $b['status'] !== 'cancelled';
        $willBeActive = $status !== 'cancelled';
        if ($wasActive && !$willBeActive) {
            $pdo->prepare('UPDATE services SET stock = stock + ? WHERE id = ?')->execute([(int) $b['qty'], (int) $b['service_id']]);
        }
        if (!$wasActive && $willBeActive) {
            if (!$svc || (int) $svc['stock'] < (int) $b['qty']) {
                return ['ok' => false, 'error' => 'Not enough stock to restore (' . ($svc ? (int) $svc['stock'] : 0) . ' left).'];
            }
            if (sd_slots_taken($pdo, (string) $b['booking_date'], $b['slot_label']) >= sd_max_per_slot($pdo)) {
                return ['ok' => false, 'error' => 'That time slot is now full, so this booking cannot be restored.'];
            }
            $pdo->prepare('UPDATE services SET stock = stock - ? WHERE id = ?')->execute([(int) $b['qty'], (int) $b['service_id']]);
        }
        $pdo->prepare('UPDATE bookings SET status = ? WHERE ref = ?')->execute([$status, $ref]);
        return ['ok' => true];
    });
}

/** REQ-07: a customer cancels their own pending booking (the email must match). */
function sd_customer_cancel(PDO $pdo, string $ref, string $email): array
{
    $found = sd_find_bookings($pdo, $email, $ref);
    if (!$found) { return ['ok' => false, 'error' => 'No matching booking was found.']; }
    if ($found[0]['status'] !== 'pending') { return ['ok' => false, 'error' => 'Only pending bookings can be cancelled online. Please contact us.']; }
    return sd_set_status($pdo, $found[0]['ref'], 'cancelled');
}

/** Owner only: delete a booking record. Stock is returned if it was still active. */
function sd_delete_booking(PDO $pdo, string $ref): array
{
    $pre = sd_get_booking($pdo, $ref);
    if (!$pre) { return ['ok' => false, 'error' => 'Booking not found.']; }
    return sd_tx($pdo, function () use ($pdo, $ref, $pre) {
        $pdo->prepare('SELECT id FROM time_slots WHERE label = ?' . sd_lock($pdo))->execute([$pre['time']]);
        $svc = sd_service_any($pdo, $pre['serviceId'], true);
        $st = $pdo->prepare('SELECT * FROM bookings WHERE ref = ?' . sd_lock($pdo));
        $st->execute([$ref]);
        $b = $st->fetch();
        if (!$b) { return ['ok' => false, 'error' => 'Booking not found.']; }
        if ($b['status'] !== 'cancelled' && $svc) {
            $pdo->prepare('UPDATE services SET stock = stock + ? WHERE id = ?')->execute([(int) $b['qty'], (int) $b['service_id']]);
        }
        $pdo->prepare('DELETE FROM bookings WHERE ref = ?')->execute([$ref]);
        return ['ok' => true];
    });
}

/* -------------------------------------------------------- accounts and login */

const SD_MAX_FAILED = 5;       // wrong passwords before the account is locked
const SD_LOCK_MINUTES = 5;

function sd_user_out(array $r): array
{
    return ['id' => (int) $r['id'], 'username' => $r['username'], 'fullName' => $r['full_name'], 'role' => $r['role'], 'createdAt' => (string) $r['created_at']];
}

function sd_get_user(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function sd_list_users(PDO $pdo): array
{
    return array_map('sd_user_out', $pdo->query('SELECT * FROM users ORDER BY role, username')->fetchAll());
}

/** REQ-14, REQ-15: add an account. The password is stored as a hash, never as plain text. */
function sd_create_user(PDO $pdo, string $username, string $fullName, string $password, string $role = 'staff'): array
{
    $username = strtolower(trim($username));
    $fullName = trim($fullName);
    if (!preg_match('/^[a-z0-9_.]{3,30}$/', $username)) { return ['ok' => false, 'error' => 'Username must be 3 to 30 characters: letters, numbers, dot or underscore.']; }
    if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) { return ['ok' => false, 'error' => 'Please enter the full name.']; }
    if (strlen($password) < 8) { return ['ok' => false, 'error' => 'Password must be at least 8 characters.']; }
    if (!in_array($role, ['owner', 'staff'], true)) { return ['ok' => false, 'error' => 'Unknown role.']; }
    $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    $st->execute([$username]);
    if ((int) $st->fetchColumn() > 0) { return ['ok' => false, 'error' => 'That username is already taken.']; }
    $pdo->prepare('INSERT INTO users (username, full_name, password_hash, role, failed_attempts, created_at) VALUES (?, ?, ?, ?, 0, ?)')
        ->execute([$username, $fullName, password_hash($password, PASSWORD_DEFAULT), $role, sd_now()]);
    return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
}

/** REQ-14: check a login. Five wrong passwords lock the account for a few minutes. */
function sd_login(PDO $pdo, string $username, string $password): array
{
    $username = strtolower(trim($username));
    $st = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch();
    $generic = ['ok' => false, 'error' => 'Incorrect username or password.'];
    if (!$u) {
        static $dummy = null;
        $dummy ??= password_hash('timing-placeholder', PASSWORD_DEFAULT);
        password_verify($password, $dummy); // takes the same time as a real check, so usernames cannot be guessed by timing
        return $generic;
    }
    if (!empty($u['locked_until']) && (string) $u['locked_until'] > sd_now()) {
        $mins = max(1, (int) ceil((strtotime((string) $u['locked_until']) - time()) / 60));
        return ['ok' => false, 'error' => "Too many wrong passwords. Try again in $mins minute(s)."];
    }
    if (!password_verify($password, $u['password_hash'])) {
        $n = (int) $u['failed_attempts'] + 1;
        if ($n >= SD_MAX_FAILED) {
            $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s', time() + SD_LOCK_MINUTES * 60), (int) $u['id']]);
        } else {
            $pdo->prepare('UPDATE users SET failed_attempts = ? WHERE id = ?')->execute([$n, (int) $u['id']]);
        }
        return $generic;
    }
    $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?')->execute([(int) $u['id']]);
    return ['ok' => true, 'user' => sd_user_out($u)];
}

/** Owner only: remove a staff account. You cannot delete yourself or the last owner. */
function sd_delete_user(PDO $pdo, int $id, int $actorId): array
{
    $u = sd_get_user($pdo, $id);
    if (!$u) { return ['ok' => false, 'error' => 'Account not found.']; }
    if ($id === $actorId) { return ['ok' => false, 'error' => 'You cannot delete your own account.']; }
    if ($u['role'] === 'owner') {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn();
        if ($n <= 1) { return ['ok' => false, 'error' => 'You cannot delete the last owner account.']; }
    }
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

/** Owner only: set a new password for someone (also clears any lock). */
function sd_set_password(PDO $pdo, int $id, string $new): array
{
    if (strlen($new) < 8) { return ['ok' => false, 'error' => 'Password must be at least 8 characters.']; }
    if (!sd_get_user($pdo, $id)) { return ['ok' => false, 'error' => 'Account not found.']; }
    $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), $id]);
    return ['ok' => true];
}

function sd_change_own_password(PDO $pdo, int $id, string $current, string $new): array
{
    $u = sd_get_user($pdo, $id);
    if (!$u || !password_verify($current, $u['password_hash'])) { return ['ok' => false, 'error' => 'Your current password is not correct.']; }
    return sd_set_password($pdo, $id, $new);
}

/* ------------------------------------------------------------- demo helpers */

/** Owner only: put the demo services and settings back and delete all bookings. Accounts are kept. */
function sd_reset_demo(PDO $pdo): array
{
    return sd_tx($pdo, function () use ($pdo) {
        foreach (['bookings', 'customers', 'blocked_dates', 'settings', 'time_slots', 'services'] as $t) {
            $pdo->exec("DELETE FROM $t");
        }
        sd_seed($pdo);
        return ['ok' => true];
    });
}

/** Owner only: add three sample bookings so a demo does not start empty. */
function sd_load_sample(PDO $pdo): array
{
    $svcs = sd_services($pdo);
    $slots = sd_slots($pdo);
    if (count($svcs) < 1 || count($slots) < 1) { return ['ok' => false, 'error' => 'Add at least one service and one time slot first.']; }
    $people = [
        ['Maria Santos', '09171234567', 'maria@example.com'],
        ['Juan Dela Cruz', '09181234567', 'juan@example.com'],
        ['Ana Reyes', '09191234567', 'ana@example.com'],
    ];
    $added = 0;
    foreach ($people as $i => $p) {
        $svc = $svcs[$i % count($svcs)];
        $r = sd_place_booking($pdo, [
            'name' => $p[0], 'phone' => $p[1], 'email' => $p[2], 'serviceId' => $svc['id'], 'qty' => 1,
            'date' => date('Y-m-d', strtotime('+' . ($i + 2) . ' days')), 'time' => $slots[$i % count($slots)], 'notes' => 'Sample data',
        ]);
        if ($r['ok']) {
            $added++;
            if ($i === 0) { sd_set_status($pdo, $r['booking']['ref'], 'confirmed'); }
        }
    }
    return ['ok' => true, 'added' => $added];
}
