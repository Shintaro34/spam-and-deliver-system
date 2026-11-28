<?php
declare(strict_types=1);

/**
 * Command-line test runner:  php tools/run_tests.php [output-file]
 * Runs all automated test cases on a temporary SQLite database (no MySQL needed).
 */

if (PHP_SAPI !== 'cli') { exit('Run this from the command line.'); }
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR, "The pdo_sqlite PHP extension is needed to run the tests.\n"); exit(2); }

date_default_timezone_set('Asia/Manila');
require __DIR__ . '/tests_lib.php';

$catalog = [];
foreach (sd_test_catalog() as $t) { $catalog[$t['id']] = $t; }

$out = "Spam & Deliver - Automated test results\nPHP " . PHP_VERSION . ' - ' . date('Y-m-d H:i') . "\n\n";
$pass = 0;
$results = sd_run_tests();
foreach ($results as $r) {
    $t = $catalog[$r['id']];
    $out .= str_pad($r['id'], 7) . str_pad(implode(',', $t['req']), 18) . str_pad($r['pass'] ? 'PASS' : 'FAIL', 6) . $t['name']
          . ($r['pass'] ? '' : "\n        -> " . $r['detail']) . "\n";
    if ($r['pass']) { $pass++; }
}
$out .= "\nSummary: $pass / " . count($results) . " passed\n";
echo $out;
if (isset($argv[1])) { file_put_contents($argv[1], $out); }
exit($pass === count($results) ? 0 : 1);
