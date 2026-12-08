<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

$db = null;

function failInvite(int $status, string $message): never
{
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

function checkInvite($invite, DateTimeZone $timezone): void
{
    if (
        !$invite ||
        !empty($invite['accepted_at']) ||
        !empty($invite['revoked_at']) ||
        !in_array($invite['role'], ['Admin', 'Superadmin'], true) ||
        new DateTimeImmutable($invite['expires_at'], $timezone)
            <= new DateTimeImmutable('now', $timezone)
    ) {
        failInvite(403, 'This invitation is invalid, expired, or already used.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failInvite(405, 'Use POST.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failInvite(400, 'Invalid invitation information.');
}

$action = $input['action'] ?? '';
$code = $input['code'] ?? '';

if (
    !is_string($action) ||
    !in_array($action, ['inspect', 'accept'], true) ||
    !is_string($code) ||
    !preg_match('/^[a-f0-9]{32}$/i', trim($code))
) {
    failInvite(400, 'Enter a valid invitation code.');
}

$codeHash = hash('sha256', strtolower(trim($code)), true);
$timezone = new DateTimeZone('Asia/Manila');

try {
    $db = connectDatabase();

    $lookup = $db->prepare(
        'SELECT id, email, role, expires_at, revoked_at, accepted_at
         FROM staff_invitations
         WHERE code_hash = ?
         LIMIT 1'
    );
    $lookup->execute([$codeHash]);
    $invite = $lookup->fetch();

    checkInvite($invite, $timezone);

    if ($action === 'inspect') {
        echo json_encode([
            'email' => $invite['email'],
            'role' => $invite['role'],
            'expires_at' => $invite['expires_at'],
        ]);
        exit;
    }

    $fields = $input['fields'] ?? null;
    $recovery = $input['recovery'] ?? null;

    if (!is_array($fields) || !is_array($recovery)) {
        failInvite(400, 'Complete the registration form.');
    }

    foreach ([
        'first', 'middle', 'last', 'suffix',
        'sex', 'birthdate', 'email', 'password',
    ] as $key) {
        if (!isset($fields[$key]) || !is_string($fields[$key])) {
            failInvite(400, 'Complete the registration form.');
        }
    }

    $first = trim($fields['first']);
    $middle = trim($fields['middle']);
    $last = trim($fields['last']);
    $suffix = trim($fields['suffix']);
    $sex = trim($fields['sex']);
    $birthdate = $fields['birthdate'];
    $email = strtolower(trim($fields['email']));
    $password = $fields['password'];

    if (
        !preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $first) ||
        !preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $last) ||
        ($middle !== '' && !preg_match('/^[\p{L}]{1,2}$/u', $middle)) ||
        mb_strlen($suffix) > 12 ||
        !in_array($sex, ['Male', 'Female'], true)
    ) {
        failInvite(400, 'Please check your profile information.');
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $birthdate,
        $timezone
    );

    if (
        !$date ||
        $date->format('Y-m-d') !== $birthdate ||
        $birthdate < '1000-01-01' ||
        $birthdate > (new DateTimeImmutable('today', $timezone))
            ->format('Y-m-d')
    ) {
        failInvite(400, 'Enter a valid date of birth.');
    }

    if ($email !== strtolower($invite['email'])) {
        failInvite(400, 'Use the email address assigned to this invitation.');
    }

    if (
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        str_contains($password, "\0") ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[a-z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[^a-zA-Z0-9\s]/', $password)
    ) {
        failInvite(400, 'Password does not meet the requirements.');
    }

    $allowedQuestions = [
        'What was the name of your childhood best friend?',
        'What is the nickname only your family uses for you?',
        'What was the first movie you remember watching in a cinema?',
        'What is the name of the street you lived on before Grade 6?',
        'What food did you dislike the most as a child?',
    ];

    if (count($recovery) !== 3) {
        failInvite(400, 'Choose three security questions.');
    }

    $answers = [];
    $seen = [];

    foreach ($recovery as $item) {
        if (
            !is_array($item) ||
            !isset($item['question'], $item['answer']) ||
            !is_string($item['question']) ||
            !is_string($item['answer'])
        ) {
            failInvite(400, 'Check your security questions.');
        }

        $question = $item['question'];
        $answer = trim($item['answer']);

        if (
            !in_array($question, $allowedQuestions, true) ||
            isset($seen[$question]) ||
            !preg_match('/^[\p{L} ]{1,99}$/u', $answer) ||
            strlen($answer) > 72
        ) {
            failInvite(400, 'Check your security questions and answers.');
        }

        $seen[$question] = true;

        $normalized = mb_strtolower(
            preg_replace('/\s+/u', ' ', $answer),
            'UTF-8'
        );

        $answers[] = [
            $question,
            password_hash($normalized, PASSWORD_DEFAULT),
        ];
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $db->beginTransaction();

    // Recheck while locked to prevent using the invitation twice.
    $lockedLookup = $db->prepare(
        'SELECT id, email, role, expires_at, revoked_at, accepted_at
         FROM staff_invitations
         WHERE code_hash = ?
         LIMIT 1 FOR UPDATE'
    );
    $lockedLookup->execute([$codeHash]);
    $invite = $lockedLookup->fetch();

    checkInvite($invite, $timezone);

    if ($email !== strtolower($invite['email'])) {
        failInvite(400, 'Use the email address assigned to this invitation.');
    }

    $existing = $db->prepare(
        'SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE'
    );
    $existing->execute([$email]);

    if ($existing->fetch()) {
        failInvite(409, 'This email already has an account.');
    }

    $id = $db->query('SELECT UUID()')->fetchColumn();

    $createUser = $db->prepare(
        'INSERT INTO users
         (id, email, password_hash, role, first_name, middle_name,
          last_name, name_suffix, sex, birthdate)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $createUser->execute([
        $id,
        $email,
        $passwordHash,
        $invite['role'],
        $first,
        $middle,
        $last,
        $suffix,
        $sex,
        $birthdate,
    ]);

    $createQuestion = $db->prepare(
        'INSERT INTO user_recovery_questions
         (user_id, question, answer_hash)
         VALUES (?, ?, ?)'
    );

    foreach ($answers as [$question, $answerHash]) {
        $createQuestion->execute([$id, $question, $answerHash]);
    }

    $acceptedAt = (new DateTimeImmutable('now', $timezone))
        ->format('Y-m-d H:i:s');

    $markAccepted = $db->prepare(
        'UPDATE staff_invitations
         SET accepted_at = ?, accepted_user_id = ?
         WHERE id = ?
           AND accepted_at IS NULL
           AND revoked_at IS NULL'
    );
    $markAccepted->execute([$acceptedAt, $id, $invite['id']]);

    if ($markAccepted->rowCount() !== 1) {
        failInvite(409, 'This invitation is no longer available.');
    }

    recordActivity(
        $db,
        $id,
        'Created staff account',
        'Completed staff registration through an approved invitation.'
    );

    $db->commit();

    http_response_code(201);
    echo json_encode([
        'message' => 'Staff account created. Please sign in.',
        'id' => $id,
        'email' => $email,
        'role' => $invite['role'],
    ]);
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($error instanceof PDOException && $error->getCode() === '23000') {
        failInvite(409, 'This email may already have an account.');
    }

    failInvite(500, 'Staff registration is temporarily unavailable.');
}