<?php

function loadAssessmentExemptionToken(
    PDO $db,
    string $assessmentId,
    string $classId,
    string $studentId,
    ?string $tokenId = null
): ?array {
    $sql =
        'SELECT
            t.id,
            t.token_hash,
            t.starts_at,
            t.expires_at,
            t.created_at,
            t.used_at,
            t.revoked_at,
            r.status AS request_status
         FROM assessment_exemption_tokens AS t
         INNER JOIN assessment_exemption_requests AS r
            ON r.id = t.request_id
         WHERE r.assessment_id = ?
           AND r.class_id = ?
           AND r.student_id = ?';

    $parameters = [$assessmentId, $classId, $studentId];

    if ($tokenId !== null) {
        $sql .= ' AND t.id = ?';
        $parameters[] = $tokenId;
    }

    $sql .= ' LIMIT 1 FOR UPDATE';

    $query = $db->prepare($sql);
    $query->execute($parameters);

    $token = $query->fetch();

    return $token ?: null;
}

function validateAssessmentExemptionWindow(
    array $token,
    DateTimeImmutable $now,
    DateTimeZone $timezone
): DateTimeImmutable {
    if ($token['request_status'] !== 'Approved' ||
        $token['revoked_at'] !== null) {
        throw new InvalidArgumentException(
            'This make-up access is unavailable.'
        );
    }

    $startsAt = new DateTimeImmutable(
        $token['starts_at'],
        $timezone
    );

    $expiresAt = new DateTimeImmutable(
        $token['expires_at'],
        $timezone
    );

    if ($now < $startsAt) {
        throw new InvalidArgumentException(
            'The make-up access window has not started.'
        );
    }

    if ($now >= $expiresAt) {
        throw new InvalidArgumentException(
            'The make-up access window has ended.'
        );
    }

    return $expiresAt;
}
function resolveAssessmentAttemptAccess(
    PDO $db,
    array $attempt,
    string $studentId,
    DateTimeZone $timezone
): array {
    foreach ([
        'assessment_id',
        'class_id',
        'exemption_token_id',
        'end_at',
        'closed_at',
    ] as $field) {
        if (!array_key_exists($field, $attempt)) {
            throw new RuntimeException(
                'Required attempt access information is missing.'
            );
        }
    }

    $end = new DateTimeImmutable(
        $attempt['end_at'],
        $timezone
    );

    $closed = $attempt['closed_at'] !== null;

    if ($attempt['exemption_token_id'] === null) {
        return [
            'end' => $end,
            'closed' => $closed,
        ];
    }

    $token = loadAssessmentExemptionToken(
        $db,
        $attempt['assessment_id'],
        $attempt['class_id'],
        $studentId,
        $attempt['exemption_token_id']
    );

    if (!$token ||
        $token['request_status'] !== 'Approved' ||
        $token['used_at'] === null ||
        $token['revoked_at'] !== null) {
        return [
            'end' => $end,
            'closed' => true,
        ];
    }

    $end = new DateTimeImmutable(
        $token['expires_at'],
        $timezone
    );

    if ($closed) {
        $issuedAt = new DateTimeImmutable(
            $token['created_at'],
            $timezone
        );

        $closedAt = new DateTimeImmutable(
            $attempt['closed_at'],
            $timezone
        );

        $closed = $issuedAt <= $closedAt;
    }

    return [
        'end' => $end,
        'closed' => $closed,
    ];
}