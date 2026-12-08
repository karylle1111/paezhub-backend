<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failAccountList(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failAccountList(405, 'Use GET to retrieve accounts.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$userId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

// Release the session lock before querying the database.
session_write_close();

if (!$userId || $sessionVersion === null) {
    failAccountList(401, 'Please sign in.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $authQuery = $db->prepare(
        'SELECT role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $authQuery->execute([$userId]);
    $currentUser = $authQuery->fetch();

    if (
        !$currentUser ||
        (int) $currentUser['session_version'] !== (int) $sessionVersion
    ) {
        failAccountList(401, 'Your session has expired.');
    }

    if ($currentUser['role'] !== 'Superadmin') {
        failAccountList(403, 'Only Super Admin can view all accounts.');
    }

    $query = $db->query(
        'SELECT
            u.id,
            u.email,
            u.role,
            u.first_name,
            u.middle_name,
            u.last_name,
            u.name_suffix,
            u.sex,
            u.birthdate,
            u.suspended_at,
            u.deleted_at,
            academic.grade,
            academic.strand,
            academic.section
         FROM users AS u
         LEFT JOIN student_academic_details AS academic
            ON academic.user_id = u.id
           AND u.role = \'Student\'
         ORDER BY u.last_name, u.first_name, u.email'
    );

    $accounts = [];

    foreach ($query->fetchAll() as $row) {
        $nameParts = array_filter(
            [
                $row['first_name'],
                $row['middle_name'],
                $row['last_name'],
                $row['name_suffix'],
            ],
            static fn($value) =>
                $value !== null && trim($value) !== ''
        );

        $name = implode(' ', $nameParts);

        $accounts[] = [
            'id' => $row['id'],
            'email' => $row['email'],
            'role' => $row['role'],
            'suspended' => $row['suspended_at'] !== null,
            'deleted_at' => $row['deleted_at'],
            'name' => $name !== '' ? $name : $row['email'],
            'profile' => [
                'first' => $row['first_name'] ?? '',
                'middle' => $row['middle_name'] ?? '',
                'last' => $row['last_name'] ?? '',
                'suffix' => $row['name_suffix'] ?? '',
                'sex' => $row['sex'] ?? '',
                'birthdate' => $row['birthdate'] ?? '',
            ],
            'academic' => $row['role'] === 'Student'
                && $row['grade'] !== null
                ? [
                    'grade' => $row['grade'],
                    'strand' => $row['strand'],
                    'section' => $row['section'],
                ]
                : null,
        ];
    }

    echo json_encode(
        ['accounts' => $accounts],
        JSON_UNESCAPED_UNICODE
    );
} catch (Throwable $error) {
    failAccountList(500, 'The account list is temporarily unavailable.');
}