<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to create an account.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

function failRequest(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)
    || !isset($input['fields'], $input['recovery'])
    || !is_array($input['fields'])
    || !is_array($input['recovery'])) {
    failRequest(400, 'Invalid registration information.');
}

$fields = $input['fields'];
$recovery = $input['recovery'];
$sectionId = $fields['sectionId'] ?? '';

if (!is_string($sectionId)
    || !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $sectionId
    )) {
    failRequest(400, 'Choose your official section.');
}

foreach (['first', 'middle', 'last', 'suffix', 'sex', 'birthdate', 'email', 'password'] as $key) {
    if (!isset($fields[$key]) || !is_string($fields[$key])) {
        failRequest(400, 'Please complete the registration form.');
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

if (!preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $first)
    || !preg_match('/^[\p{L}][\p{L} -]{0,98}$/u', $last)
    || ($middle !== '' && !preg_match('/^[\p{L}]{1,2}$/u', $middle))
    || mb_strlen($suffix) > 12
    || !in_array($sex, ['Male', 'Female'], true)) {
    failRequest(400, 'Please check your profile information.');
}

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);

$date = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $birthdate,
    $timezone
);

if (
    !$date ||
    $date->format('Y-m-d') !== $birthdate ||
    $date > $today
) {
    failRequest(400, 'Enter a valid date of birth.');
}

$age = $date->diff($today)->y;

if ($age < 16 || $age >= 60) {
    failRequest(
        400,
        'Students must be at least 16 years old and younger than 60.'
    );
}
if (strlen($email) > 254
    || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || !preg_match('/^[a-z0-9._%+\-]+@gmail\.com$/i', $email)) {
    failRequest(400, 'Enter a valid Gmail address.');
}

if (strlen($password) < 8 || strlen($password) > 72
    || !preg_match('/[A-Z]/', $password)
    || !preg_match('/[a-z]/', $password)
    || !preg_match('/[0-9]/', $password)
    || !preg_match('/[^a-zA-Z0-9\s]/', $password)) {
    failRequest(400, 'Password does not meet the requirements.');
}

$allowedQuestions = [
    'What was the name of your childhood best friend?',
    'What is the nickname only your family uses for you?',
    'What was the first movie you remember watching in a cinema?',
    'What is the name of the street you lived on before Grade 6?',
    'What food did you dislike the most as a child?',
];

if (count($recovery) !== 3) {
    failRequest(400, 'Choose three security questions.');
}

$answers = [];
$seen = [];

foreach ($recovery as $item) {
    if (!is_array($item)
        || !isset($item['question'], $item['answer'])
        || !is_string($item['question'])
        || !is_string($item['answer'])) {
        failRequest(400, 'Check your security questions.');
    }

    $question = $item['question'];
    $answer = trim($item['answer']);

    if (!in_array($question, $allowedQuestions, true)
        || isset($seen[$question])
        || !preg_match('/^[\p{L} ]{1,99}$/u', $answer)
        || strlen($answer) > 72) {
        failRequest(400, 'Check your security questions and answers.');
    }

    $seen[$question] = true;
    $answers[] = [$question, $answer];
}

try {
    $db = connectDatabase();
    $db->beginTransaction();
        $sectionQuery = $db->prepare(
        "SELECT
            sec.id,
            sec.name,
            sec.grade,
            strand.name AS strand
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         INNER JOIN users AS adviser ON adviser.id = sec.adviser_id
         WHERE sec.id = ?
           AND sec.deleted_at IS NULL
           AND strand.is_active = 1
           AND adviser.role = 'Admin'
           AND adviser.suspended_at IS NULL
           AND adviser.deleted_at IS NULL
         LIMIT 1 FOR SHARE"
    );
    $sectionQuery->execute([$sectionId]);
    $officialSection = $sectionQuery->fetch();

    if (!$officialSection) {
        $db->rollBack();
        failRequest(
            400,
            'This section is unavailable. Reload the section choices.'
        );
    }

    // The server assigns both the ID and the Student role.
    $id = $db->query('SELECT UUID()')->fetchColumn();

    $statement = $db->prepare(
        'INSERT INTO users
         (id, email, password_hash, role, first_name, middle_name,
          last_name, name_suffix, sex, birthdate)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $statement->execute([
        $id,
        $email,
        password_hash($password, PASSWORD_DEFAULT),
        'Student',
        $first,
        $middle,
        $last,
        $suffix,
        $sex,
        $birthdate,
    ]);

    $questionStatement = $db->prepare(
        'INSERT INTO user_recovery_questions (user_id, question, answer_hash)
         VALUES (?, ?, ?)'
    );

    foreach ($answers as [$question, $answer]) {
        // We will use the same normalization when recovery is implemented.
        $normalized = mb_strtolower(
            preg_replace('/\s+/u', ' ', trim($answer)),
            'UTF-8'
        );

        $questionStatement->execute([
            $id,
            $question,
            password_hash($normalized, PASSWORD_DEFAULT),
        ]);
    }
    $academicQuery = $db->prepare(
        'INSERT INTO student_academic_details
            (user_id, grade, strand, section)
         VALUES (?, ?, ?, ?)'
    );
    $academicQuery->execute([
        $id,
        $officialSection['grade'],
        $officialSection['strand'],
        $officialSection['name'],
    ]);

    $requestedAt = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    $membershipQuery = $db->prepare(
        "INSERT INTO student_section_memberships
            (student_id, section_id, verification_status, requested_at)
         VALUES (?, ?, 'Pending', ?)"
    );
    $membershipQuery->execute([
        $id,
        $officialSection['id'],
        $requestedAt,
    ]);
    recordActivity(
        $db,
        $id,
        'Created student account',
        'Completed student registration.'
    );


    $db->commit();

    http_response_code(201);
    echo json_encode(['message' => 'Student account created.']);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($error instanceof PDOException && $error->getCode() === '23000') {
        failRequest(409, 'This email may already be registered.');
    }

    failRequest(500, 'Account creation is temporarily unavailable.');
}