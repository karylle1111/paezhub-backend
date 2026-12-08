<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failStaffInvitation($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failStaffInvitation(405, 'Use POST to create an invitation.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failStaffInvitation(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failStaffInvitation(400, 'Invalid invitation details.');
}

$email = $input['email'] ?? '';
$role = $input['role'] ?? '';

if (!is_string($email) ||
    !is_string($role) ||
    !in_array($role, ['Admin', 'Superadmin'], true)) {
    failStaffInvitation(400, 'Choose a valid recipient and role.');
}

$email = strtolower(trim($email));

$emailPattern = $role === 'Admin'
    ? '/^[a-z0-9._%+\-]+@(?:deped\.gov\.ph|gmail\.com)$/i'
    : '/^[a-z0-9._%+\-]+@gmail\.com$/i';

if (strlen($email) > 254 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    !preg_match($emailPattern, $email)) {
    failStaffInvitation(
        400,
        $role === 'Admin'
            ? 'Use a Gmail or DepEd email address.'
            : 'Use a Gmail address for Super Admin.'
    );
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failStaffInvitation(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Superadmin') {
        failStaffInvitation(403, 'Only Super Admin can invite staff.');
    }

    $inviteQuery = $db->prepare(
        'SELECT id, accepted_at
         FROM staff_invitations
         WHERE email = ?
         LIMIT 1 FOR UPDATE'
    );
    $inviteQuery->execute([$email]);
    $existing = $inviteQuery->fetch();

    if ($existing && $existing['accepted_at'] !== null) {
        failStaffInvitation(409, 'This invitation has already been accepted.');
    }

    $accountQuery = $db->prepare(
        'SELECT id FROM users
         WHERE email = ?
         LIMIT 1 FOR UPDATE'
    );
    $accountQuery->execute([$email]);

    if ($accountQuery->fetch()) {
        failStaffInvitation(409, 'An account already exists for that email.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $createdAt = $now->format('Y-m-d H:i:s');
    $expiresAt = $now->modify('+24 hours')->format('Y-m-d H:i:s');

    $code = bin2hex(random_bytes(16));
    $codeHash = hash('sha256', $code, true);

    if ($existing) {
        $id = $existing['id'];

        $update = $db->prepare(
            'UPDATE staff_invitations
             SET role = ?,
                 code_hash = ?,
                 created_by = ?,
                 created_at = ?,
                 expires_at = ?,
                 revoked_at = NULL
             WHERE id = ?'
        );

        $update->execute([
            $role,
            $codeHash,
            $user['id'],
            $createdAt,
            $expiresAt,
            $id,
        ]);
    } else {
        $id = $db->query('SELECT UUID()')->fetchColumn();

        $insert = $db->prepare(
            'INSERT INTO staff_invitations
                (id, email, role, code_hash,
                 created_by, created_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $insert->execute([
            $id,
            $email,
            $role,
            $codeHash,
            $user['id'],
            $createdAt,
            $expiresAt,
        ]);
    }

    $db->commit();

    http_response_code($existing ? 200 : 201);
    echo json_encode([
        'message' => 'Staff invitation ready.',
        'id' => $id,
        'email' => $email,
        'role' => $role,
        'code' => $code,
        'expires_at' => $expiresAt,
    ]);

} catch (Throwable $error) {
    failStaffInvitation(500, 'Could not create the staff invitation.');
}