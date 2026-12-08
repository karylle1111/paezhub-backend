<?php

function connectDatabase(): PDO
{
    $host = getenv('MYSQLHOST') ?: (getenv('PAEZ_DB_HOST') ?: '127.0.0.1');
    $port = getenv('MYSQLPORT') ?: (getenv('PAEZ_DB_PORT') ?: '3307');
    $dbname = getenv('MYSQLDATABASE') ?: (getenv('PAEZ_DB_NAME') ?: 'paez_hub');
    $username = getenv('MYSQLUSER') ?: (getenv('PAEZ_DB_USER') ?: 'paez_app');

    $password = getenv('MYSQLPASSWORD');
    if ($password === false || $password === '') {
        $password = getenv('PAEZ_DB_PASSWORD');
    }

    if ($password === false || $password === '') {
        throw new RuntimeException('Database password is not configured.');
    }

    return new PDO(
        "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}