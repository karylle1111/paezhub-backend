<?php

// This script is for local development only.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only run from the command line.');
}

require __DIR__ . '/database.php';

echo "Test student email: ";
$email = strtolower(trim(fgets(STDIN)));

echo "Test password (visible while typing): ";
$password = rtrim(fgets(STDIN), "\r\n");

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    exit("Please enter a valid email address.\n");
}

if (strlen($password) < 12) {
    exit("Use a test password with at least 12 characters.\n");
}

try {
    $db = connectDatabase();

    // Generate a unique account ID.
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $id = sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );

    $statement = $db->prepare(
        'INSERT INTO users (id, email, password_hash, role)
         VALUES (?, ?, ?, ?)'
    );

    $statement->execute([
        $id,
        $email,
        password_hash($password, PASSWORD_DEFAULT),
        'Student',
    ]);

    echo "Test student created successfully.\n";
} catch (PDOException $error) {
    if ($error->getCode() === '23000') {
        echo "An account with that email may already exist.\n";
    } else {
        echo "Could not create the test account. Check the database connection.\n";
    }
}