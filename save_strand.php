<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST for strand actions.']);
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$actorId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;
session_write_close();

if (!$actorId || $sessionVersion === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$action = is_array($input) ? ($input['action'] ?? null) : null;

if (!in_array($action, ['create', 'edit', 'delete', 'restore'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid strand action.']);
    exit;
}

$name = '';

if (in_array($action, ['create', 'edit'], true)) {
    if (!isset($input['name']) || !is_string($input['name'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter the strand name.']);
        exit;
    }

    $name = preg_replace('/\s+/u', ' ', trim($input['name']));

    if ($name === null || $name === ''
        || mb_strlen($name) > 50
        || preg_match('/[\p{Cc}\p{Cf}]/u', $name)) {
        http_response_code(400);
        echo json_encode([
            'error' => 'Use a strand name containing 1–50 characters.',
        ]);
        exit;
    }
}

if ($action !== 'create') {
    if (!isset(
            $input['id'],
            $input['original_name'],
            $input['original_is_active']
        )
        || !is_string($input['id'])
        || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $input['id']
        )
        || !is_string($input['original_name'])
        || !is_bool($input['original_is_active'])) {
        http_response_code(400);
        echo json_encode([
            'error' => 'Reload the strand list before making changes.',
        ]);
        exit;
    }
}

require __DIR__ . '/database.php';

$db = null;

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$actorId]);
    $user = $userQuery->fetch();

    if (!$user
        || (int) $user['session_version'] !== (int) $sessionVersion
        || $user['suspended_at'] !== null
        || $user['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($user['role'] !== 'Superadmin') {
        throw new RuntimeException(
            'Only a Superadmin can manage strands.',
            403
        );
    }

    if ($action === 'create') {
        $id = $db->query('SELECT UUID()')->fetchColumn();

        $insert = $db->prepare(
            'INSERT INTO strands (id, name, is_active)
             VALUES (?, ?, 1)'
        );
        $insert->execute([$id, $name]);
    } else {
        $id = $input['id'];

        $query = $db->prepare(
            'SELECT id, name, is_active
             FROM strands
             WHERE id = ?
             LIMIT 1 FOR UPDATE'
        );
        $query->execute([$id]);
        $strand = $query->fetch();

        if (!$strand) {
            throw new RuntimeException('Strand not found.', 404);
        }

        if ($strand['name'] !== $input['original_name']
            || (bool) $strand['is_active']
                !== $input['original_is_active']) {
            throw new RuntimeException(
                'This strand has changed. Reload the list and try again.',
                409
            );
        }

        if ($action === 'edit') {
            if (!(bool) $strand['is_active']) {
                throw new RuntimeException(
                    'Restore this strand before editing it.',
                    409
                );
            }

            $update = $db->prepare(
                'UPDATE strands SET name = ? WHERE id = ?'
            );
            $update->execute([$name, $id]);

            // Existing tables store strand names rather than strand IDs.
            foreach (['classes', 'student_academic_details'] as $table) {
                $updateReferences = $db->prepare(
                    "UPDATE {$table} SET strand = ? WHERE strand = ?"
                );
                $updateReferences->execute([$name, $strand['name']]);
            }
        } else {
            $active = $action === 'restore' ? 1 : 0;

            $update = $db->prepare(
                'UPDATE strands SET is_active = ? WHERE id = ?'
            );
            $update->execute([$active, $id]);
        }
    }

    $query = $db->prepare(
        'SELECT id, name, is_active, created_at
         FROM strands WHERE id = ?'
    );
    $query->execute([$id]);
    $saved = $query->fetch();
    $saved['is_active'] = (bool) $saved['is_active'];

    $db->commit();

    echo json_encode([
        'message' => 'Strand updated successfully.',
        'strand' => $saved,
    ]);
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($error instanceof PDOException
        && (int) ($error->errorInfo[1] ?? 0) === 1062) {
        http_response_code(409);
        echo json_encode([
            'error' => 'That strand name already exists. '
                . 'Restore it if it was deleted.',
        ]);
        exit;
    }

    $status = $error instanceof RuntimeException
        && !($error instanceof PDOException)
        && in_array($error->getCode(), [401, 403, 404, 409], true)
            ? $error->getCode()
            : 500;

    http_response_code($status);

    echo json_encode([
        'error' => $status === 500
            ? 'The strand action is temporarily unavailable.'
            : $error->getMessage(),
    ]);
}