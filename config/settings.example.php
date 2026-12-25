<?php
// Copy this file to settings.php and edit it. Never commit settings.php.
return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'golfadmin',
    'db_user' => 'golfadmin',
    'db_password' => '',
    // Set true only if your MySQL account may create a database.
    'create_database' => false,
    'setup_key' => 'REPLACE-WITH-A-LONG-RANDOM-PRIVATE-KEY',
    'league_name' => 'Golf League',
    'timezone' => 'America/New_York',
    'public_reports' => false,
    // Keep the course names and order fixed once the league starts.
    // The first and second slots retain legacy tee column names internally.
    'courses' => [
        'Course A' => ['tees'=>['White','Gold','Red'], 'ctp_holes'=>[4,8,14,17], 'front_par'=>35, 'back_par'=>36],
        'Course B' => ['tees'=>['White','Gold','Red'], 'ctp_holes'=>[9,12,15,17], 'front_par'=>35, 'back_par'=>36],
    ],
    'fees' => ['stablefordBase'=>2.00, 'scrambleBase'=>3.00, 'ctpPerMade'=>0.25],
];
