<?php
/**
 * Copy this file to config.php and fill in your values.
 * config.php holds passwords: never commit it or share it.
 */
return [
    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'cbt_v2',
        'user'     => 'cbt_user',
        'password' => 'change-me',
    ],

    // The address the site is served from, without a trailing slash.
    // Leave empty to work it out from each request.
    'base_url' => '',

    // 'production' hides error details from users; 'development' shows them.
    'environment' => 'production',

    'timezone' => 'Africa/Lagos',

    // Seconds of grace after the timer reaches zero, so answers sent on a slow network still count.
    'submit_grace_seconds' => 30,

    // A long random string used to sign result slips. Set once and never change it.
    'app_key' => '',
];
