<?php

function getEnvValue(string $key): ?string
{
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        return null;
    }
    return (string) $value;
}

function connectDatabase(): PDO
{
    $host = getEnvValue('MYSQLHOST') ?? getEnvValue('PAEZ_DB_HOST') ?? '127.0.0.1';
    $port = getEnvValue('MYSQLPORT') ?? getEnvValue('PAEZ_DB_PORT') ?? '3307';
    $dbname = getEnvValue('MYSQLDATABASE') ?? getEnvValue('PAEZ_DB_NAME') ?? 'paez_hub';
    $username = getEnvValue('MYSQLUSER') ?? getEnvValue('PAEZ_DB_USER') ?? 'paez_app';
    $password = getEnvValue('MYSQLPASSWORD') ?? getEnvValue('PAEZ_DB_PASSWORD');

    if ($password === null) {
        $mysqlUrl = getEnvValue('MYSQL_URL');
        if ($mysqlUrl !== null) {
            $parts = parse_url($mysqlUrl);
            if (is_array($parts)) {
                $host = $parts['host'] ?? $host;
                $port = isset($parts['port']) ? (string) $parts['port'] : $port;
                $dbname = isset($parts['path']) ? ltrim($parts['path'], '/') : $dbname;
                $username = $parts['user'] ?? $username;
                $password = $parts['pass'] ?? null;
            }
        }
    }

    if ($password === null) {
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