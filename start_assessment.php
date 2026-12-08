<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failStart($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failStart(405, 'Use POST to start an assessment.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failStart(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failStart(400, 'Invalid request data.');
}

$assessmentId = $input['assessment_id'] ?? '';
$classId = $input['class_id'] ?? '';
$pin = $input['pin'] ?? '';
$resume = ($input['resume'] ?? false) === true;

$usingMakeup = array_key_exists('exemption_token', $input);
$exemptionToken = $input['exemption_token'] ?? '';

if ($usingMakeup) {
    if ($resume ||
        !is_string($exemptionToken) ||
        !preg_match('/^[a-fA-F0-9]{32}$/', trim($exemptionToken))) {
        failStart(400, 'Enter a valid make-up token.');
    }

    $exemptionToken = strtolower(trim($exemptionToken));
}

if (!$resume && !$usingMakeup &&
    (!is_string($pin) || !preg_match('/^\d{4}$/', $pin))) {
    failStart(400, 'Enter a valid 4-digit PIN.');
}
$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($assessmentId) ||
    !preg_match($uuidPattern, $assessmentId) ||
    !is_string($classId) ||
    !preg_match($uuidPattern, $classId)) {
    failStart(400, 'Invalid assessment or class.');
}
require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';
require __DIR__ . '/assessment_exemption_access.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        failStart(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failStart(403, 'Only students can start an assessment.');
    }

    $db->beginTransaction();

    // Lock the assessment row while checking or creating the attempt.
    $assessmentQuery = $db->prepare(
        'SELECT a.*
         FROM assessments AS a
         INNER JOIN assessment_classes AS ac ON ac.assessment_id = a.id
         INNER JOIN classes AS c ON c.id = ac.class_id
         INNER JOIN class_enrollments AS e ON e.class_id = c.id
         WHERE a.id = ?
           AND c.id = ?
           AND e.student_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $assessmentQuery->execute([
        $assessmentId,
        $classId,
        $user['id'],
        'Published',
    ]);

    $assessment = $assessmentQuery->fetch();

    if (!$assessment) {
        $db->rollBack();
        failStart(404, 'Assessment is unavailable.');
    }
    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $start = new DateTimeImmutable($assessment['start_at'], $timezone);
    $end = new DateTimeImmutable($assessment['end_at'], $timezone);

    $exemptionTokenId = null;

    $accessAttemptQuery = $db->prepare(
        'SELECT id, class_id, status, deadline_at, exemption_token_id
         FROM assessment_attempts
         WHERE assessment_id = ? AND student_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $accessAttemptQuery->execute([$assessmentId, $user['id']]);
    $accessAttempt = $accessAttemptQuery->fetch();

    if ($accessAttempt &&
        ($accessAttempt['class_id'] !== $classId ||
         $accessAttempt['status'] !== 'InProgress')) {
        failStart(403, 'This assessment attempt cannot be started.');
    }

    if ($resume && !$accessAttempt) {
        failStart(403, 'No active assessment attempt is available to resume.');
    }

    $resumingMakeup = $resume &&
        !empty($accessAttempt['exemption_token_id']);

    if ($usingMakeup || $resumingMakeup) {
        $makeupAccess = loadAssessmentExemptionToken(
            $db,
            $assessmentId,
            $classId,
            $user['id'],
            $resumingMakeup
                ? $accessAttempt['exemption_token_id']
                : null
        );

        if (!$makeupAccess) {
            failStart(403, 'No make-up access is available for this student.');
        }

        if ($usingMakeup &&
            !password_verify($exemptionToken, $makeupAccess['token_hash'])) {
            failStart(403, 'Incorrect make-up token.');
        }

        if ($accessAttempt) {
            if ($accessAttempt['exemption_token_id'] !== $makeupAccess['id'] ||
                $makeupAccess['used_at'] === null) {
                failStart(409, 'An existing attempt cannot use this token.');
            }
        } elseif ($makeupAccess['used_at'] !== null) {
            failStart(403, 'This make-up token has already been used.');
        }

        try {
            $end = validateAssessmentExemptionWindow(
                $makeupAccess,
                $now,
                $timezone
            );
        } catch (InvalidArgumentException $error) {
            failStart(403, $error->getMessage());
        }

        if ($assessment['closed_at'] !== null) {
            $closedAt = new DateTimeImmutable(
                $assessment['closed_at'],
                $timezone
            );
            $issuedAt = new DateTimeImmutable(
                $makeupAccess['created_at'],
                $timezone
            );

            if ($issuedAt <= $closedAt) {
                failStart(
                    403,
                    'Ask your teacher to issue make-up access after the assessment closure.'
                );
            }
        }

        $exemptionTokenId = $makeupAccess['id'];
    } else {
        if (!empty($accessAttempt['exemption_token_id'])) {
            failStart(403, 'Use resume to continue your make-up attempt.');
        }

        if ($assessment['closed_at'] !== null) {
            failStart(403, 'This assessment has been closed by the teacher.');
        }

        if ($now < $start || $now >= $end) {
            failStart(403, 'The assessment is outside its scheduled time.');
        }
    }

    if ($accessAttempt) {
        $existingDeadline = new DateTimeImmutable(
            $accessAttempt['deadline_at'],
            $timezone
        );

        if ($now >= $existingDeadline) {
            failStart(403, 'The time for this attempt has ended.');
        }
    }


if (!$resume && !$usingMakeup) {
$createPinAttempts = $db->prepare(
    'INSERT INTO assessment_pin_attempts
        (assessment_id, class_id, student_id)
     VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE student_id = student_id'
);
$createPinAttempts->execute([$assessmentId, $classId, $user['id']]);

$pinAttemptsQuery = $db->prepare(
    'SELECT failed_attempts, locked_until
     FROM assessment_pin_attempts
     WHERE assessment_id = ? AND class_id = ? AND student_id = ?
     LIMIT 1
     FOR UPDATE'
);
$pinAttemptsQuery->execute([$assessmentId, $classId, $user['id']]);
$pinAttempts = $pinAttemptsQuery->fetch();

$failedAttempts = (int) $pinAttempts['failed_attempts'];

if (!empty($pinAttempts['locked_until'])) {
    $lockedUntil = new DateTimeImmutable($pinAttempts['locked_until'], $timezone);

    if ($now < $lockedUntil) {
        $db->rollBack();
        failStart(429, 'Too many incorrect PINs. Try again later.');
    }

    // The lock has expired, so begin a new set of attempts.
    $failedAttempts = 0;
}

$pinQuery = $db->prepare(
    'SELECT pin_hash
     FROM assessment_pins
     WHERE assessment_id = ?
       AND class_id = ?
       AND revoked_at IS NULL
       AND starts_at <= ?
       AND expires_at > ?
     ORDER BY created_at DESC
     LIMIT 1'
);

$nowString = $now->format('Y-m-d H:i:s');
$pinQuery->execute([
    $assessmentId,
    $classId,
    $nowString,
    $nowString,
]);

$activePin = $pinQuery->fetch();

if (!$activePin) {
    $db->rollBack();
    failStart(403, 'No active PIN is available. Ask your teacher.');
}

if (!password_verify($pin, $activePin['pin_hash'])) {
    $failedAttempts++;
    $lockedUntil = $failedAttempts >= 5
        ? $now->modify('+15 minutes')->format('Y-m-d H:i:s')
        : null;

    $updatePinAttempts = $db->prepare(
        'UPDATE assessment_pin_attempts
         SET failed_attempts = ?, locked_until = ?
         WHERE assessment_id = ? AND class_id = ? AND student_id = ?'
    );
    $updatePinAttempts->execute([
        $failedAttempts,
        $lockedUntil,
        $assessmentId,
        $classId,
        $user['id'],
    ]);

    // Commit the failed attempt before returning the error.
    $db->commit();

    if ($lockedUntil !== null) {
        failStart(429, 'Too many incorrect PINs. Try again in 15 minutes.');
    }

    failStart(403, 'Incorrect assessment PIN.');
}

// A correct PIN clears previous failed attempts.
$resetPinAttempts = $db->prepare(
    'UPDATE assessment_pin_attempts
     SET failed_attempts = 0, locked_until = NULL
     WHERE assessment_id = ? AND class_id = ? AND student_id = ?'
);
$resetPinAttempts->execute([$assessmentId, $classId, $user['id']]);
}
    $attemptQuery = $db->prepare(
        'SELECT id, class_id, status, started_at, deadline_at, exemption_token_id,
        visibility_hidden_count, visibility_lock_version,
        visibility_locked_at, visibility_unlocked_at
         FROM assessment_attempts
         WHERE assessment_id = ? AND student_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $attemptQuery->execute([$assessmentId, $user['id']]);
    $attempt = $attemptQuery->fetch();

    if ($attempt) {
        if ($attempt['class_id'] !== $classId ||
            $attempt['status'] !== 'InProgress') {
            $db->rollBack();
            failStart(403, 'This assessment attempt cannot be started.');
        }

        $deadline = new DateTimeImmutable($attempt['deadline_at'], $timezone);

        if ($now >= $deadline) {
            $db->rollBack();
            failStart(403, 'The time for this attempt has ended.');
        }

    } else {
        $deadline = $end;

        if ((int) $assessment['is_asynchronous'] === 1) {
            $minutes = (int) $assessment['time_limit_minutes'];

            if ($minutes < 1 || $minutes > 300) {
                $db->rollBack();
                failStart(400, 'The assessment time limit is invalid.');
            }

            $timeLimit = $now->modify('+' . $minutes . ' minutes');

            if ($timeLimit < $deadline) {
                $deadline = $timeLimit;
            }
        }

        $attemptId = $db->query('SELECT UUID()')->fetchColumn();
        $startedAt = $now->format('Y-m-d H:i:s');
        $deadlineAt = $deadline->format('Y-m-d H:i:s');

        $insert = $db->prepare(
            'INSERT INTO assessment_attempts
                (id, assessment_id, class_id, student_id,
                 status, started_at, deadline_at, exemption_token_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $insert->execute([
            $attemptId,
            $assessmentId,
            $classId,
            $user['id'],
            'InProgress',
            $startedAt,
            $deadlineAt,
            $exemptionTokenId,
        ]);

        if ($exemptionTokenId !== null) {
            $consumeToken = $db->prepare(
                'UPDATE assessment_exemption_tokens
                 SET used_at = ?
                 WHERE id = ?
                   AND used_at IS NULL
                   AND revoked_at IS NULL'
            );

            $consumeToken->execute([
                $startedAt,
                $exemptionTokenId,
            ]);

            if ($consumeToken->rowCount() !== 1) {
                throw new RuntimeException(
                    'The make-up token could not be redeemed.'
                );
            }
        }

        recordActivity(
            $db,
            $user['id'],
            'Started assessment',
            'Assessment: ' . $assessment['title']
                . ' | Attempt ID: ' . $attemptId
        );

        $attempt = [
            'id' => $attemptId,
            'class_id' => $classId,
            'status' => 'InProgress',
            'started_at' => $startedAt,
            'deadline_at' => $deadlineAt,
            'exemption_token_id' => $exemptionTokenId,
            'visibility_hidden_count' => 0,
            'visibility_lock_version' => 0,
            'visibility_locked_at' => null,
            'visibility_unlocked_at' => null,
        ];
    }

    // Do not return correct_answer to the student.
    $questionQuery = $db->prepare(
    'SELECT q.id, q.position, q.question_type, q.question_text, q.choices,
            CASE
                WHEN a.scoring = "uniform" THEN a.uniform_points
                ELSE q.points
            END AS points
     FROM assessment_questions AS q
     INNER JOIN assessments AS a ON a.id = q.assessment_id
     WHERE q.assessment_id = ?
     ORDER BY q.position'
);
    $questionQuery->execute([$assessmentId]);
    $questions = $questionQuery->fetchAll();

    foreach ($questions as &$question) {
        $question['choices'] = json_decode($question['choices'], true);
    }
    unset($question);
    // Load any order already assigned to this attempt.
$orderQuery = $db->prepare(
    'SELECT question_order, choice_orders
     FROM assessment_attempts
     WHERE id = ?
     LIMIT 1
     FOR UPDATE'
);
$orderQuery->execute([$attempt['id']]);
$orderRow = $orderQuery->fetch();

if (!$orderRow || !$questions) {
    throw new RuntimeException('Assessment questions are unavailable.');
}

$questionsById = [];

foreach ($questions as $question) {
    if (!is_array($question['choices'])) {
        throw new RuntimeException('Invalid question choices.');
    }

    $questionsById[$question['id']] = $question;
}

if ($orderRow['question_order'] === null && $orderRow['choice_orders'] === null) {
    // First start: generate an order and save it for future resumes.
    $questionOrder = array_keys($questionsById);

    if ((int) $assessment['shuffle_questions'] === 1) {
        shuffle($questionOrder);
    }

    $choiceOrders = [];

    foreach ($questionsById as $questionId => $question) {
        $indices = array_keys($question['choices']);

        if ((int) $assessment['shuffle_choices'] === 1 && count($indices) > 1) {
            shuffle($indices);
        }

        $choiceOrders[$questionId] = $indices;
    }

    $saveOrder = $db->prepare(
        'UPDATE assessment_attempts
         SET question_order = ?, choice_orders = ?
         WHERE id = ?'
    );

    $saveOrder->execute([
        json_encode($questionOrder, JSON_THROW_ON_ERROR),
        json_encode((object) $choiceOrders, JSON_THROW_ON_ERROR),
        $attempt['id'],
    ]);
} elseif ($orderRow['question_order'] !== null && $orderRow['choice_orders'] !== null) {
    $questionOrder = json_decode(
        $orderRow['question_order'], true, 512, JSON_THROW_ON_ERROR
    );
    $choiceOrders = json_decode(
        $orderRow['choice_orders'], true, 512, JSON_THROW_ON_ERROR
    );
} else {
    throw new RuntimeException('The saved assessment order is incomplete.');
}

// Check the saved order before returning it.
if (!is_array($questionOrder) || !is_array($choiceOrders)) {
    throw new RuntimeException('The saved assessment order is invalid.');
}

$expectedIds = array_keys($questionsById);
$actualIds = $questionOrder;
sort($expectedIds);
sort($actualIds);

if ($expectedIds !== $actualIds) {
    throw new RuntimeException('The saved question order does not match.');
}

$orderedQuestions = [];

foreach ($questionOrder as $questionId) {
    $question = $questionsById[$questionId];
    $indices = $choiceOrders[$questionId] ?? null;

    if (!is_array($indices)) {
        throw new RuntimeException('A saved choice order is missing.');
    }

    $expectedIndices = array_keys($question['choices']);
    $actualIndices = $indices;
    sort($expectedIndices);
    sort($actualIndices);

    if ($expectedIndices !== $actualIndices) {
        throw new RuntimeException('A saved choice order does not match.');
    }

    $question['option_order'] = $indices;
    $orderedQuestions[] = $question;
}

$questions = $orderedQuestions;

    $answerQuery = $db->prepare(
        'SELECT question_id, response
         FROM attempt_answers
         WHERE attempt_id = ?'
    );
    $answerQuery->execute([$attempt['id']]);
    $answers = $answerQuery->fetchAll();

    foreach ($answers as &$answer) {
        $answer['response'] = json_decode($answer['response'], true);
    }
    unset($answer);

    $db->commit();

    echo json_encode([
        'attempt' => $attempt,
        'questions' => $questions,
        'answers' => $answers,
        'server_time' => $now->format('Y-m-d H:i:s'),
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not start the assessment.']);
}