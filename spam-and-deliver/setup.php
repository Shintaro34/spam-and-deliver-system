<?php
declare(strict_types=1);

/**
 * One-time setup. Creates the MySQL database, the tables, the demo services and the owner account.
 * Browser:       open http://localhost/spam-and-deliver/setup.php
 * Command line:  php setup.php owner_username "Owner Full Name" owner_password
 * After an owner exists this page refuses to run again.
 */

require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/logic.php';
require __DIR__ . '/inc/install.php';

if (PHP_SAPI === 'cli') {
    if ($argc < 4) { fwrite(STDERR, "Usage: php setup.php <username> \"<Full Name>\" <password>\n"); exit(2); }
    $r = sd_install(['username' => $argv[1], 'fullName' => $argv[2], 'password' => $argv[3]]);
    echo $r['ok'] ? "Setup finished. Owner account \"{$argv[1]}\" created.\n" : 'Setup failed: ' . $r['error'] . "\n";
    exit($r['ok'] ? 0 : 1);
}

$error = '';
$done = false;
$alreadyInstalled = false;
try {
    $alreadyInstalled = sd_is_installed(sd_pdo());
} catch (Throwable $e) {
    $alreadyInstalled = false; // database does not exist yet
}

if (!$alreadyInstalled && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password2'] ?? '')) {
        $error = 'The two passwords are not the same.';
    } else {
        $r = sd_install(['username' => (string) ($_POST['username'] ?? ''), 'fullName' => (string) ($_POST['fullName'] ?? ''), 'password' => (string) ($_POST['password'] ?? '')]);
        $done = $r['ok'];
        $error = $r['ok'] ? '' : $r['error'];
    }
}
$h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Setup – Spam &amp; Deliver</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body>
  <header class="site-header"><span class="brand">Spam <span>&amp;</span> Deliver</span></header>
  <main>
    <div class="panel login" style="max-width:480px">
      <h2>First-time setup</h2>
      <?php if ($done): ?>
        <p>✅ The database, tables and demo services were created, and your owner account is ready.</p>
        <p><a class="btn" href="index.html#/admin">Go to the admin login</a></p>
        <p class="hint">For safety this page will not run again.</p>
      <?php elseif ($alreadyInstalled): ?>
        <p>The system is already set up.</p>
        <p><a class="btn" href="index.html#/admin">Go to the admin login</a></p>
      <?php else: ?>
        <p class="hint">This creates the MySQL database <b><?= $h((string) (sd_config()['db_name'] ?? '')) ?></b> and the first <b>owner</b> account. MySQL must be running. If your MySQL user or password is not the XAMPP default, edit <code>inc/config.php</code> first.</p>
        <?php if ($error): ?><p class="error"><?= $h($error) ?></p><?php endif; ?>
        <form method="post" autocomplete="off">
          <label for="fullName">Owner full name</label>
          <input id="fullName" name="fullName" required value="<?= $h((string) ($_POST['fullName'] ?? '')) ?>">
          <label for="username" style="margin-top:.8rem">Owner username</label>
          <input id="username" name="username" required pattern="[A-Za-z0-9_.]{3,30}" value="<?= $h((string) ($_POST['username'] ?? '')) ?>">
          <label for="password" style="margin-top:.8rem">Password (at least 8 characters)</label>
          <input id="password" name="password" type="password" minlength="8" required>
          <label for="password2" style="margin-top:.8rem">Repeat password</label>
          <input id="password2" name="password2" type="password" minlength="8" required>
          <p><button class="btn" type="submit">Create database and owner account</button></p>
        </form>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
