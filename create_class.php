<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to create a class.']);
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid class information.']);
    exit;
}

foreach (['subject', 'grade', 'strand', 'section', 'description'] as $key) {
    if (!isset($input[$key]) || !is_string($input[$key])) {
        http_response_code(400);
        echo json_encode(['error' => 'Complete the class information.']);
        exit;
    }
}

$subject = trim($input['subject']);
$grade = trim($input['grade']);
$strand = trim($input['strand']);
$section = trim($input['section']);
$description = trim($input['description']);
$schedule = $input['schedule'] ?? null;

if ($subject === '' || mb_strlen($subject) > 99
    || !in_array($grade, ['Grade 11', 'Grade 12'], true)
    || $strand === '' || mb_strlen($strand) > 50
    || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .-]{0,39}$/u', $section)
    || mb_strlen($description) > 500
    || !is_array($schedule)
    || count($schedule) < 1
    || count($schedule) > 14) {
    http_response_code(400);
    echo json_encode(['error' => 'Check the class details and schedule.']);
    exit;
}

$days = [
    'Monday', 'Tuesday', 'Wednesday', 'Thursday',
    'Friday', 'Saturday', 'Sunday'
];

$checkedSlots = [];

foreach ($schedule as $slot) {
    if (!is_array($slot)
        || !isset($slot['day'], $slot['start'], $slot['end'])
        || !is_string($slot['day'])
        || !is_string($slot['start'])
        || !is_string($slot['end'])
        || !in_array($slot['day'], $days, true)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $slot['start'])
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $slot['end'])
        || $slot['end'] <= $slot['start']) {
        http_response_code(400);
        echo json_encode(['error' => 'Check each meeting time.']);
        exit;
    }

    foreach ($checkedSlots as $previous) {
        if ($slot['day'] === $previous['day']
            && $slot['start'] < $previous['end']
            && $slot['end'] > $previous['start']) {
            http_response_code(400);
            echo json_encode(['error' => 'Meeting times must not overlap.']);
            exit;
        }
    }

    $checkedSlots[] = $slot;
}

try {
    $db = connectDatabase();

    // Check the account's current role and session version in MySQL.
    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user
        || (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired. Please sign in again.']);
        exit;
    }

    if ($user['role'] !== 'Admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Only a teacher can create a class.']);
        exit;
    }

    $db->beginTransaction();
        // Only an active strand from the database can be used.
    $strandQuery = $db->prepare(
        'SELECT name FROM strands
         WHERE name = ? AND is_active = 1
         LIMIT 1 FOR SHARE'
    );
    $strandQuery->execute([$strand]);
    $savedStrand = $strandQuery->fetchColumn();

    if ($savedStrand === false) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['error' => 'Please select an active strand.']);
        exit;
    }

    $strand = $savedStrand;
        $officialQuery = $db->prepare(
        "SELECT sec.name, sec.grade, strand.name AS strand
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         INNER JOIN users AS adviser ON adviser.id = sec.adviser_id
         WHERE sec.grade = ?
           AND strand.name = ?
           AND sec.name = ?
           AND sec.deleted_at IS NULL
           AND strand.is_active = 1
           AND adviser.role = 'Admin'
           AND adviser.suspended_at IS NULL
           AND adviser.deleted_at IS NULL
         LIMIT 1 FOR SHARE"
    );
    $officialQuery->execute([$grade, $strand, $section]);
    $official = $officialQuery->fetch();

    if (!$official) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode([
            'error' => 'Choose an available official section created by Superadmin.',
        ]);
        exit;
    }

    $grade = $official['grade'];
    $strand = $official['strand'];
    $section = $official['name'];

       $classId = $db->query('SELECT UUID()')->fetchColumn();

    // Keep only A–Z, take the first three letters, and pad with X.
    $letters = preg_replace('/[^A-Z]/', '', strtoupper($subject));
    $prefix = str_pad(substr($letters, 0, 3), 3, 'X');

    // Grade is already validated as Grade 11 or Grade 12 above.
    $gradeCode = substr($grade, -2);

    // Excludes 0, O, 1, I, and L.
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    $classQuery = $db->prepare(
        'INSERT INTO classes
         (id, teacher_id, subject, grade, strand, section, description, class_code)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $created = false;

    // Retry if another class already has the generated code.
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $suffix = '';

        for ($i = 0; $i < 3; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $classCode = $prefix . $gradeCode . '-' . $suffix;

        try {
            $classQuery->execute([
                $classId,
                $user['id'],
                $subject,
                $grade,
                $strand,
                $section,
                $description,
                $classCode,
            ]);

            $created = true;
            break;
        } catch (PDOException $error) {
            // MySQL error 1062 means a unique value already exists.
            if (($error->errorInfo[1] ?? null) !== 1062) {
                throw $error;
            }
        }
    }

    if (!$created) {
        throw new RuntimeException('Could not generate a unique class code.');
    }

    $scheduleQuery = $db->prepare(
        'INSERT INTO class_schedules
         (id, class_id, day_of_week, start_time, end_time)
         VALUES (?, ?, ?, ?, ?)'
    );

    foreach ($checkedSlots as $slot) {
        $scheduleId = $db->query('SELECT UUID()')->fetchColumn();

        $scheduleQuery->execute([
            $scheduleId,
            $classId,
            $slot['day'],
            $slot['start'],
            $slot['end'],
        ]);
    }

        recordActivity(
        $db,
        $user['id'],
        'Created class',
        $subject . ' | ' . $grade . ' | '
            . $strand . ' | ' . $section
    );

    $db->commit();

    http_response_code(201);
    echo json_encode([
        'message' => 'Class created.',
        'class' => [
            'id' => $classId,
            'subject' => $subject,
            'grade' => $grade,
            'strand' => $strand,
            'section' => $section,
            'description' => $description,
            'class_code' => $classCode,
            'schedule' => $checkedSlots,
        ],
    ]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Class creation is temporarily unavailable.']);
}