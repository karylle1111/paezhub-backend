<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failAccountSecurity($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failAccountSecurity(405, 'Use POST to manage security questions.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failAccountSecurity(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failAccountSecurity(400, 'Invalid request data.');
}

$action = $input['action'] ?? '';
$currentPassword = $input['current_password'] ?? '';

if (!in_array($action, ['load', 'save'], true) ||
    !is_string($currentPassword) ||
    $currentPassword === '' ||
    strlen($currentPassword) > 72 ||
    str_contains($currentPassword, "\0")) {
    failAccountSecurity(400, 'Enter your current password.');
}

$allowedQuestions = [
    'What was the name of your childhood best friend?',
    'What is the nickname only your family uses for you?',
    'What was the first movie you remember watching in a cinema?',
    'What is the name of the street you lived on before Grade 6?',
    'What food did you dislike the most as a child?',
];

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, password_hash, session_version
         FROM users WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failAccountSecurity(401, 'Your session has expired.');
    }

    $createCounter = $db->prepare(
        'INSERT IGNORE INTO login_attempts (user_id) VALUES (?)'
    );
    $createCounter->execute([$user['id']]);

    $counterQuery = $db->prepare(
        'SELECT failed_attempts, locked_until,
                (locked_until IS NOT NULL AND locked_until > NOW()) AS locked
         FROM login_attempts WHERE user_id = ? FOR UPDATE'
    );
    $counterQuery->execute([$user['id']]);
    $counter = $counterQuery->fetch();

    if ((int) $counter['locked'] === 1) {
        failAccountSecurity(
            429,
            'Password verification is temporarily locked. Try again later.'
        );
    }

    $failures = $counter['locked_until'] !== null
        ? 0
        : (int) $counter['failed_attempts'];

    if (!password_verify($currentPassword, $user['password_hash'])) {
        $failures++;

        $updateCounter = $db->prepare(
            'UPDATE login_attempts
             SET failed_attempts = ?,
                 locked_until = CASE
                     WHEN ? >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                     ELSE NULL
                 END
             WHERE user_id = ?'
        );
        $updateCounter->execute([$failures, $failures, $user['id']]);
        $db->commit();

        failAccountSecurity(
            $failures >= 5 ? 429 : 403,
            $failures >= 5
                ? 'Too many incorrect passwords. Try again in 15 minutes.'
                : 'Your current password is incorrect.'
        );
    }

    $questionQuery = $db->prepare(
        'SELECT question, answer_hash
         FROM user_recovery_questions
         WHERE user_id = ? ORDER BY id FOR UPDATE'
    );
    $questionQuery->execute([$user['id']]);
    $existing = $questionQuery->fetchAll();

    $questions = array_column($existing, 'question');

    if ($action === 'save') {
        $items = $input['questions'] ?? null;

        if (!is_array($items) || count($items) !== 3) {
            failAccountSecurity(400, 'Choose three security questions.');
        }

        $existingHashes = array_column($existing, 'answer_hash', 'question');
        $prepared = [];
        $seen = [];

        foreach ($items as $item) {
            if (!is_array($item) ||
                !isset($item['question'], $item['answer']) ||
                !is_string($item['question']) ||
                !is_string($item['answer'])) {
                failAccountSecurity(400, 'Check your questions and answers.');
            }

            $question = $item['question'];
            $answer = mb_strtolower(
                preg_replace('/\s+/u', ' ', trim($item['answer'])),
                'UTF-8'
            );

            if (!in_array($question, $allowedQuestions, true) ||
                isset($seen[$question])) {
                failAccountSecurity(400, 'Choose three different valid questions.');
            }

            $seen[$question] = true;

            if ($answer === '') {
                if (!isset($existingHashes[$question])) {
                    failAccountSecurity(400, 'Enter an answer for each new question.');
                }

                $hash = $existingHashes[$question];
            } else {
                if (!preg_match('/^[\p{L} ]{1,99}$/u', $answer) ||
                    strlen($answer) > 72) {
                    failAccountSecurity(
                        400,
                        'Answers must contain letters and spaces and fit within 72 bytes.'
                    );
                }

                $hash = password_hash($answer, PASSWORD_DEFAULT);

                if ($hash === false) {
                    throw new RuntimeException('Answer hashing failed.');
                }
            }

            $prepared[] = [$question, $hash];
        }

        $delete = $db->prepare(
            'DELETE FROM user_recovery_questions WHERE user_id = ?'
        );
        $delete->execute([$user['id']]);

        $insert = $db->prepare(
            'INSERT INTO user_recovery_questions
                (user_id, question, answer_hash)
             VALUES (?, ?, ?)'
        );

        foreach ($prepared as [$question, $hash]) {
            $insert->execute([$user['id'], $question, $hash]);
        }

        $updateVersion = $db->prepare(
            'UPDATE users SET session_version = session_version + 1
             WHERE id = ?'
        );
        $updateVersion->execute([$user['id']]);

        $clearRecoveryCounter = $db->prepare(
            'UPDATE recovery_attempts
             SET failed_attempts = 0, locked_until = NULL
             WHERE user_id = ?'
        );
        $clearRecoveryCounter->execute([$user['id']]);

        $questions = array_column($prepared, 0);
    }

    $clearCounter = $db->prepare(
        'UPDATE login_attempts
         SET failed_attempts = 0, locked_until = NULL
         WHERE user_id = ?'
    );
    $clearCounter->execute([$user['id']]);

    if ($action === 'save') {
        recordActivity(
            $db,
            $user['id'],
            'Updated security questions',
            'Successfully updated account recovery questions.'
        );
    }

    $db->commit();

    if ($action === 'save') {
        $_SESSION['session_version'] = (int) $user['session_version'] + 1;
    }

    echo json_encode([
        'message' => $action === 'save'
            ? 'Security questions updated.'
            : 'Security questions unlocked.',
        'questions' => $questions,
    ]);

} catch (Throwable $error) {
    failAccountSecurity(500, 'Could not manage your security questions.');
}