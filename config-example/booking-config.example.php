<?php
// Copy OUTSIDE public_html as booking-config.php; permissions 0600. Never put real values here.
return [
    'DB_HOST' => 'localhost', 'DB_PORT' => '3306',
    'DB_NAME' => 'CPANEL_DATABASE_NAME', 'DB_USER' => 'CPANEL_DATABASE_USER',
    'DB_PASS' => 'REPLACE_ME', 'DB_CHARSET' => 'utf8mb4',
    // Random secret >=32 characters; erase after setup. Never send it in a URL.
    'SETUP_TOKEN' => '',
];
