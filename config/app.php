<?php

function env_value($key, $default = null)
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

return [
    'name' => 'PracticePortal',
    'db' => [
        'host' => env_value('DB_HOST', 'postgres'),
        'port' => env_value('DB_PORT', '5432'),
        'name' => env_value('DB_DATABASE', 'practice_portal'),
        'user' => env_value('DB_USERNAME', 'practice_user'),
        'password' => env_value('DB_PASSWORD', 'practice_password'),
    ],
    'jwt' => [
        'secret' => env_value('JWT_SECRET', 'change-this-secret-in-production'),
        'access_ttl' => 60 * 60 * 24,
        'refresh_ttl' => 60 * 60 * 24 * 7,
    ],
];
