<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST for recovery.']);
    exit;
}

require __DIR__ . '/database.php';

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input) || !isset($input['email']) || !is_string($input['email'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email address.']);
    exit;
}

$email = strtolower(trim($input['email']));

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email address.']);
    exit;
}

try {
    $db = connectDatabase();

    $statement = $db->prepare(
        'SELECT r.question
         FROM user_recovery_questions AS r
         INNER JOIN users AS u ON u.id = r.user_id
         WHERE u.email = ?
         ORDER BY r.id'
    );

    $statement->execute([$email]);
    $questions = $statement->fetchAll(PDO::FETCH_COLUMN);

    if (count($questions) !== 3) {
        http_response_code(400);
        echo json_encode(['error' => 'Recovery is unavailable for this account.']);
        exit;
    }

    echo json_encode(['questions' => $questions]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Recovery is temporarily unavailable.']);
}