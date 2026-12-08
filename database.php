<?php

function connectDatabase(): PDO
{
    $password = getenv('PAEZ_DB_PASSWORD');

    if ($password === false || $password === '') {
        throw new RuntimeException('Database password is not configured.');
    }

    return new PDO(
        'mysql:host=localhost;dbname=paez_hub;charset=utf8mb4',
        'paez_app',
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}