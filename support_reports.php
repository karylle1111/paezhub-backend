<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failSupport($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if (!in_array($method, ['GET', 'POST'], true)) {
    failSupport(405, 'Use GET or POST for support reports.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failSupport(401, 'Please sign in.');
}

$input = [];

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input) ||
        !in_array($input['action'] ?? '', ['create', 'update'], true)) {
        failSupport(400, 'Invalid support action.');
    }
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    if ($method === 'POST') {
        $db->beginTransaction();
    }

    $userQuery = $db->prepare(
        'SELECT id, email, role, session_version, first_name, last_name
         FROM users WHERE id = ? LIMIT 1' .
        ($method === 'POST' ? ' FOR UPDATE' : '')
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failSupport(401, 'Your session has expired.');
    }

    if ($method === 'GET') {
        if ($user['role'] !== 'Superadmin') {
            failSupport(403, 'Only Super Admin can open support triage.');
        }

        $reports = $db->query(
            'SELECT r.*, u.first_name, u.last_name,
                    u.email AS reporter_email
             FROM support_reports AS r
             INNER JOIN users AS u ON u.id = r.reporter_id
             ORDER BY r.submitted_at DESC, r.report_number DESC'
        )->fetchAll();

        $updates = $db->query(
            'SELECT h.*, u.first_name, u.last_name,
                    u.email AS editor_email
             FROM support_report_updates AS h
             INNER JOIN users AS u ON u.id = h.changed_by
             ORDER BY h.changed_at, h.id'
        )->fetchAll();

        $history = [];

        foreach ($updates as $update) {
            $history[$update['report_id']][] = $update;
        }

        foreach ($reports as &$report) {
            $report['updates'] = $history[$report['id']] ?? [];
        }
        unset($report);

        echo json_encode(['reports' => $reports]);
        exit;
    }

    $now = (new DateTimeImmutable(
        'now', new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    if ($input['action'] === 'create') {
        $kind = $input['kind'] ?? '';
        $summary = $input['summary'] ?? '';
        $description = $input['description'] ?? '';
        $device = $input['device'] ?? '';
        $rating = $input['rating'] ?? null;

        if (!is_string($kind) ||
            !in_array($kind, [
                'Technical issue', 'Assessment error', 'Feedback',
            ], true) ||
            !is_string($summary) ||
            !is_string($description) ||
            !is_string($device)) {
            failSupport(400, 'Invalid report details.');
        }

        $summary = trim($summary);
        $description = trim($description);
        $device = trim($device);

        if ($summary === '' || mb_strlen($summary) > 99 ||
            $description === '' || mb_strlen($description) > 500 ||
            mb_strlen($device) > 1024) {
            failSupport(400, 'Check the report summary and description.');
        }

        if ($rating === '') {
            $rating = null;
        }

        if (is_string($rating) && preg_match('/^[1-5]$/', $rating)) {
            $rating = (int) $rating;
        }

        if ($rating !== null &&
            (!is_int($rating) || $rating < 1 || $rating > 5)) {
            failSupport(400, 'Choose a rating from 1 to 5.');
        }

        $section = null;

        if ($user['role'] === 'Student') {
            $sectionQuery = $db->prepare(
                'SELECT section FROM student_academic_details
                 WHERE user_id = ? LIMIT 1'
            );
            $sectionQuery->execute([$user['id']]);
            $savedSection = $sectionQuery->fetchColumn();
            $section = $savedSection === false ? null : $savedSection;
        }

        $id = $db->query('SELECT UUID()')->fetchColumn();

        $insert = $db->prepare(
            'INSERT INTO support_reports
                (id, reporter_id, reporter_role, section,
                 kind, summary, description, rating, device,
                 submitted_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $insert->execute([
            $id, $user['id'], $user['role'], $section,
            $kind, $summary, $description, $rating, $device,
            $now, $now,
        ]);

        $number = $db->lastInsertId();
        $db->commit();

        http_response_code(201);
        echo json_encode([
            'message' => 'Report submitted.',
            'report' => [
                'id' => $id,
                'report_number' => $number,
                'reporter_id' => $user['id'],
                'reporter_role' => $user['role'],
                'reporter_email' => $user['email'],
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'section' => $section,
                'kind' => $kind,
                'summary' => $summary,
                'description' => $description,
                'rating' => $rating,
                'device' => $device,
                'environment' => 'Local hub',
                'status' => 'Open',
                'notes' => '',
                'submitted_at' => $now,
                'updated_at' => $now,
                'updates' => [],
            ],
        ]);
        exit;
    }

    if ($user['role'] !== 'Superadmin') {
        failSupport(403, 'Only Super Admin can update reports.');
    }

    $id = $input['id'] ?? '';
    $field = $input['field'] ?? '';
    $value = $input['value'] ?? null;
    $expected = $input['expected_value'] ?? null;

    if (!is_string($id) ||
        !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $id
        ) ||
        !in_array($field, ['status', 'notes'], true) ||
        !is_string($value) ||
        !is_string($expected) ||
        mb_strlen($value) > 500 ||
        mb_strlen($expected) > 500) {
        failSupport(400, 'Invalid report update.');
    }

    if ($field === 'status' &&
        !in_array($value, ['Open', 'In Progress', 'Resolved'], true)) {
        failSupport(400, 'Choose a valid report status.');
    }

    $reportQuery = $db->prepare(
        'SELECT id, kind, status, notes
         FROM support_reports WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    $reportQuery->execute([$id]);
    $report = $reportQuery->fetch();

    if (!$report) {
        failSupport(404, 'Report not found.');
    }

    if ($report['kind'] === 'Feedback') {
        failSupport(400, 'Feedback is read-only.');
    }

    $previous = $report[$field];

    if ($value !== $previous) {
        if ($expected !== $previous) {
            failSupport(409, 'This report changed. Refresh it before saving.');
        }

        $column = $field === 'status' ? 'status' : 'notes';

        $updateReport = $db->prepare(
            'UPDATE support_reports SET ' . $column . ' = ?,
             updated_at = ?, updated_by = ? WHERE id = ?'
        );
        $updateReport->execute([$value, $now, $user['id'], $id]);

        $auditId = $db->query('SELECT UUID()')->fetchColumn();

        $audit = $db->prepare(
            'INSERT INTO support_report_updates
                (id, report_id, change_type, previous_value,
                 new_value, changed_by, changed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $audit->execute([
            $auditId, $id, $field, $previous,
            $value, $user['id'], $now,
        ]);
    }

    $db->commit();

    echo json_encode([
        'message' => 'Report updated.',
        'id' => $id,
        'field' => $field,
        'value' => $value,
        'updated_at' => $now,
    ]);

} catch (Throwable $error) {
    failSupport(500, 'Could not process the support report.');
}