<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respondError($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondError(405, 'Use POST to save a draft.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    respondError(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    respondError(400, 'Invalid draft data.');
}

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

$id = $input['id'] ?? '';
$classIds = $input['class_ids'] ?? [];
$questions = $input['questions'] ?? [];

if (!is_string($id) || !preg_match($uuidPattern, $id) ||
    !is_array($classIds) || !is_array($questions) ||
    count($classIds) > 100 || count($questions) > 100) {
    respondError(400, 'Invalid assessment data.');
}

foreach ($classIds as $classId) {
    if (!is_string($classId) || !preg_match($uuidPattern, $classId)) {
        respondError(400, 'Invalid class selection.');
    }
}

$classIds = array_values(array_unique($classIds));

foreach ($questions as $question) {
    if (!is_array($question) ||
        !isset($question['id']) ||
        !is_string($question['id']) ||
        !preg_match($uuidPattern, $question['id']) ||
        !in_array($question['kind'] ?? '', ['single', 'boolean', 'text', 'multiple'], true) ||
        !is_string($question['prompt'] ?? null) ||
        !is_array($question['choices'] ?? null) ||
        !array_key_exists('answer', $question) ||
        (!is_string($question['answer']) && !is_array($question['answer']))) {
        respondError(400, 'Invalid question data.');
    }

    foreach ($question['choices'] as $choice) {
        if (!is_string($choice)) {
            respondError(400, 'Invalid answer choices.');
        }
    }
}

function draftDate($value) {
    if ($value === '' || $value === null) {
        return null;
    }

    if (!is_string($value) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)) {
        respondError(400, 'Invalid date and time.');
    }

    $date = DateTime::createFromFormat('!Y-m-d\TH:i', $value);
    if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
        respondError(400, 'Invalid date and time.');
    }

    return $date->format('Y-m-d H:i:s');
}

$title = $input['title'] ?? '';
$type = $input['type'] ?? '';
$instructions = $input['instructions'] ?? '';

if (!is_string($title) || mb_strlen($title) > 255 ||
    !is_string($type) || mb_strlen($type) > 100 ||
    !is_string($instructions)) {
    respondError(400, 'Invalid assessment details.');
}

$start = draftDate($input['start'] ?? '');
$end = draftDate($input['end'] ?? '');
$releaseAt = draftDate($input['releaseAt'] ?? '');

$asynchronous = $input['asynchronous'] ?? true;
$shuffleQuestions = $input['shuffleQuestions'] ?? false;
$shuffleChoices = $input['shuffleChoices'] ?? false;
$autoLockEnabled = $input['autoLockEnabled'] ?? true;
$scoring = $input['scoring'] ?? 'uniform';
$scoreRelease = $input['scoreRelease'] ?? 'immediate';

if (!is_bool($asynchronous) ||
    !is_bool($shuffleQuestions) ||
    !is_bool($shuffleChoices) ||
        !is_bool($autoLockEnabled) ||
    !in_array($scoring, ['uniform', 'custom'], true) ||
    !in_array($scoreRelease, ['immediate', 'afterClose', 'scheduled', 'manual'], true)) {
    respondError(400, 'Invalid assessment settings.');
}

$minutes = $input['minutes'] ?? '';
$uniformPoints = $input['uniformPoints'] ?? '1';

if ($minutes !== '' && (
    (!is_string($minutes) && !is_int($minutes)) ||
    !preg_match('/^[0-9]+$/D', (string) $minutes) ||
    (int) $minutes < 1 ||
    (int) $minutes > 300
)) {
    respondError(
        400,
        'Enter a whole-number time limit between 1 and 300 minutes.'
    );
}

if ($start !== null && $end !== null) {
    $timezone = new DateTimeZone('Asia/Manila');
    $scheduledStart = new DateTimeImmutable($start, $timezone);
    $scheduledEnd = new DateTimeImmutable($end, $timezone);

    $allowedMinutes = intdiv(
        $scheduledEnd->getTimestamp() - $scheduledStart->getTimestamp(),
        60
    );

    if ($allowedMinutes < 1) {
        respondError(400, 'The end time must be later than the start time.');
    }

    if ($asynchronous && $minutes !== ''
        && (int) $minutes > $allowedMinutes) {
        respondError(
            400,
            'The time limit cannot exceed the scheduled allowance of '
                . $allowedMinutes . ' minutes.'
        );
    }
}

if (!is_numeric($uniformPoints) ||
    (int) $uniformPoints < 1 || (int) $uniformPoints > 100000) {
    respondError(400, 'Invalid points.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version FROM users WHERE id = ? LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        respondError(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        respondError(403, 'Access denied.');
    }

    $db->beginTransaction();

    $existingQuery = $db->prepare(
        'SELECT teacher_id, status FROM assessments WHERE id = ? FOR UPDATE'
    );
    $existingQuery->execute([$id]);
    $existing = $existingQuery->fetch();

    if ($existing &&
        ($existing['teacher_id'] !== $user['id'] || $existing['status'] !== 'Draft')) {
        $db->rollBack();
        respondError(403, 'This assessment cannot be edited as a draft.');
    }

    $classQuery = $db->prepare(
        'SELECT id FROM classes WHERE id = ? AND teacher_id = ? LIMIT 1'
    );

    foreach ($classIds as $classId) {
        $classQuery->execute([$classId, $user['id']]);
        if (!$classQuery->fetch()) {
            $db->rollBack();
            respondError(403, 'One or more selected classes are unavailable.');
        }
    }

    $values = [
        trim($title),
        $type,
        $instructions,
        $start,
        $end,
        (int) $asynchronous,
        $minutes === '' ? null : (int) $minutes,
        (int) $shuffleQuestions,
        (int) $shuffleChoices,
        $scoring,
        (int) $uniformPoints,
        $scoreRelease,
        $releaseAt,
        (int) $autoLockEnabled,
    ];

    if ($existing) {
        $save = $db->prepare(
            'UPDATE assessments SET
                title = ?, assessment_type = ?, instructions = ?,
                start_at = ?, end_at = ?, is_asynchronous = ?,
                time_limit_minutes = ?, shuffle_questions = ?,
                shuffle_choices = ?, scoring = ?, uniform_points = ?,
                score_release = ?, release_at = ?,
                auto_lock_enabled = ?
             WHERE id = ? AND teacher_id = ? AND status = ?'
        );

        $save->execute([...$values, $id, $user['id'], 'Draft']);
    } else {
        $save = $db->prepare(
            'INSERT INTO assessments
                (title, assessment_type, instructions, start_at, end_at,
                 is_asynchronous, time_limit_minutes, shuffle_questions,
                 shuffle_choices, scoring, uniform_points, score_release,
                 release_at, auto_lock_enabled, id, teacher_id, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $save->execute([...$values, $id, $user['id'], 'Draft']);
    }

    $deleteClasses = $db->prepare(
        'DELETE FROM assessment_classes WHERE assessment_id = ?'
    );
    $deleteClasses->execute([$id]);

    $insertClass = $db->prepare(
        'INSERT INTO assessment_classes (assessment_id, class_id)
         VALUES (?, ?)'
    );

    foreach ($classIds as $classId) {
        $insertClass->execute([$id, $classId]);
    }

    $deleteQuestions = $db->prepare(
        'DELETE FROM assessment_questions WHERE assessment_id = ?'
    );
    $deleteQuestions->execute([$id]);

    $insertQuestion = $db->prepare(
        'INSERT INTO assessment_questions
            (id, assessment_id, position, question_type, question_text,
             choices, correct_answer, points)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($questions as $index => $question) {
        $points = $question['points'] ?? 1;

        if (!is_numeric($points) || (int) $points < 1 || (int) $points > 100000) {
            throw new RuntimeException('Invalid question points.');
        }

        $insertQuestion->execute([
            $question['id'],
            $id,
            $index + 1,
            $question['kind'],
            $question['prompt'],
            json_encode($question['choices'], JSON_THROW_ON_ERROR),
            json_encode($question['answer'], JSON_THROW_ON_ERROR),
            (int) $points,
        ]);
    }

    recordActivity(
        $db,
        $user['id'],
        $existing ? 'Updated assessment draft' : 'Created assessment draft',
        'Assessment: ' . trim($title) . ' | ID: ' . $id
    );

    $db->commit();

    echo json_encode([
        'message' => 'Draft saved.',
        'id' => $id,
    ]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not save the assessment draft.']);
}