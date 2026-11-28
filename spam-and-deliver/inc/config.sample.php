<?php
// Sample configuration. The first time the site runs, this file is copied to
// inc/config.php. Edit config.php if your MySQL settings are different.
// XAMPP defaults are shown: user "root" with an empty password.
// Never commit inc/config.php with a real password (it is listed in .gitignore).
return [
    'db_driver' => 'mysql',
    'db_host'   => '127.0.0.1',
    'db_port'   => 3306,
    'db_name'   => 'spam_deliver',
    'db_user'   => 'root',
    'db_pass'   => '',
    'timezone'  => 'Asia/Manila',
    'low_stock' => 5,        // show "Only N left" at or below this number
    'debug'     => false,    // true shows technical error messages from the API
];
