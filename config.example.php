<?php
// Copy this file to config.php and enter YOUR hosting database settings.
return [
    'db_dsn' => 'mysql:host=YOUR_MYSQL_HOST;dbname=YOUR_DATABASE;charset=utf8mb4',
    'db_user' => 'YOUR_DATABASE_USER',
    'db_password' => 'YOUR_DATABASE_PASSWORD',
    // Choose a private random value (32+ characters), then use it at install.php.
    'setup_key' => 'CHANGE_ME_TO_A_RANDOM_SECRET_OF_32_CHARACTERS',
    'timezone' => 'Asia/Oral',
    'ai_api_key' => '',
    'ai_base_url' => 'https://api.openai.com/v1',
    'ai_model' => '', // The model available to your API account.
    'allow_registration' => true,
];
