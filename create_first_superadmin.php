<?php

// This script can only run from a terminal.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/database.php';

$db = null;
$locked = false;

try {
    $password = getenv('PAEZ_BOOTSTRAP_PASSWORD');

    if (
        !is_string($password) ||
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        str_contains($password, "\0") ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[a-z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[^a-zA-Z0-9\s]/', $password)
    ) {
        throw new RuntimeException(
            'Password must be 8–72 bytes and contain uppercase, lowercase, a number, and a special character.'
        );
    }

    $email = strtolower(trim(readline('Superadmin Gmail address: ')));
    $first = trim(readline('First name: '));
    $last = trim(readline('Last name: '));

    if (
        strlen($email) > 254 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^[a-z0-9._%+\-]+@gmail\.com$/i', $email)
    ) {
        throw new RuntimeException('Enter a valid Gmail address.');
    }

    if (
        !preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $first) ||
        !preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $last)
    ) {
        throw new RuntimeException(
            'Names must contain 1–99 letters, spaces, or hyphens.'
        );
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    unset($password);

    $db = connectDatabase();

    $locked = (int) $db->query(
        "SELECT GET_LOCK('paez_first_superadmin', 0)"
    )->fetchColumn() === 1;

    if (!$locked) {
        throw new RuntimeException(
            'Another Superadmin setup is running. Try again later.'
        );
    }

    $db->beginTransaction();

    $existingSuperadmin = $db->query(
        "SELECT id FROM users
         WHERE role = 'Superadmin'
         LIMIT 1"
    )->fetch();

    if ($existingSuperadmin) {
        throw new RuntimeException(
            'A Superadmin already exists. Use staff invitations to add another.'
        );
    }

    $existingEmail = $db->prepare(
        'SELECT id FROM users WHERE email = ? LIMIT 1'
    );
    $existingEmail->execute([$email]);

    if ($existingEmail->fetch()) {
        throw new RuntimeException(
            'This email already has an account. No changes were made.'
        );
    }

    $id = $db->query('SELECT UUID()')->fetchColumn();

    $insert = $db->prepare(
        'INSERT INTO users
         (id, email, password_hash, role, first_name, last_name)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    $insert->execute([
        $id,
        $email,
        $passwordHash,
        'Superadmin',
        $first,
        $last,
    ]);

    $db->commit();

    echo PHP_EOL;
    echo "Superadmin account created successfully." . PHP_EOL;
    echo "Email: " . $email . PHP_EOL;
    echo "Sign in through the Superadmin portal." . PHP_EOL;
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    $message = $error instanceof PDOException
        ? 'Database operation failed. Check the database credentials and schema.'
        : $error->getMessage();

    fwrite(STDERR, "Setup stopped: " . $message . PHP_EOL);
    exitCode:
    // Cleanup still runs through finally.
} finally {
    if ($locked && $db instanceof PDO) {
        $db->query(
            "SELECT RELEASE_LOCK('paez_first_superadmin')"
        );
    }
}