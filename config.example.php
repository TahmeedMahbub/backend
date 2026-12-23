<?php
/**
 * Copy this file to config.php and fill in the real values.
 * config.php is git-ignored and blocked from the web by .htaccess.
 */

return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'database' => 'hishabiz_xyz',
        'username' => 'hishabiz_abc',
        'password' => 'CHANGE_ME',
    ],

    // Front-end origins allowed to send data (regexes, matched against the Origin header).
    'allowed_origins' => [
        '#^https://tahmeed-three\.vercel\.app$#',
        '#^https://tahmeed-[a-z0-9-]+\.vercel\.app$#',   // Vercel preview deployments
        '#^http://(localhost|127\.0\.0\.1)(:\d+)?$#',     // local testing
    ],

    // Password for admin.php (the visitor dashboard). Use something long.
    'admin_password' => 'CHANGE_ME_TOO',

    // Timezone used for all stored timestamps.
    'timezone' => 'Asia/Dhaka',

    // Look up country/city/ISP/hostname from the IP via ip-api.com (free, no key).
    'geo_lookup' => true,

    // Show PHP error details in responses. Keep false in production.
    'debug' => false,
];
