<?php

require_once __DIR__ . '/grade_assessment.php';
require_once __DIR__ . '/activity_log.php';
require_once __DIR__ . '/assessment_exemption_access.php';

function finalizeDueAssessmentAttempts(PDO $db, int $limit = 100): array {
    if ($limit < 1 || $limit > 500) {
        throw new InvalidArgumentException('Invalid processing limit.');
    }

    $stats = [
        'busy' => false,
        'checked' => 0,
        'submitted' => 0,
        'skipped' => 0,
        'errors' => [],
    ];

    $lock = $db->query(
        "SELECT GET_LOCK('paezhub_deadline_worker', 0)"
    )->fetchColumn();

    if ($lock === null) {
        throw new RuntimeException('Could not acquire the worker lock.');
    }

    if ((int) $lock !== 1) {
        $stats['busy'] = true;
        return $stats;
    }

    try {
        $timezone = new DateTimeZone('Asia/Manila');
        $scanTime = (new DateTimeImmutable('now', $timezone))
            ->format('Y-m-d H:i:s');

        $candidateQuery = $db->prepare(
            'SELECT at.id, at.assessment_id
             FROM assessment_attempts AS at
             INNER JOIN assessments AS a ON a.id = at.assessment_id
             LEFT JOIN assessment_exemption_tokens AS t
                ON t.id = at.exemption_token_id
             LEFT JOIN assessment_exemption_requests AS r
                ON r.id = t.request_id
             WHERE a.status = ?
               AND at.status = ?
               AND (
                    at.deadline_at <= ?
                    OR (
                        at.exemption_token_id IS NULL
                        AND (a.end_at <= ? OR a.closed_at IS NOT NULL)
                    )
                    OR (
                        at.exemption_token_id IS NOT NULL
                        AND (
                            t.id IS NULL
                            OR r.id IS NULL
                            OR r.status <> "Approved"
                            OR t.used_at IS NULL
                            OR t.revoked_at IS NOT NULL
                            OR r.assessment_id <> at.assessment_id
                            OR r.class_id <> at.class_id
                            OR r.student_id <> at.student_id
                            OR t.expires_at <= ?
                            OR (
                                a.closed_at IS NOT NULL
                                AND t.created_at <= a.closed_at
                            )
                        )
                    )
               )
             ORDER BY at.deadline_at, at.id
             LIMIT ' . $limit
        );

        $candidateQuery->execute([
            'Published',
            'InProgress',
            $scanTime,
            $scanTime,
            $scanTime,
        ]);

        $candidates = $candidateQuery->fetchAll();
        $stats['checked'] = count($candidates);

        foreach ($candidates as $candidate) {
            try {
                $db->beginTransaction();

                // Use the same lock order as assessment start and closure.
                $assessmentQuery = $db->prepare(
                    'SELECT id, title, status, scoring, uniform_points,
                            end_at, closed_at
                     FROM assessments
                     WHERE id = ?
                     LIMIT 1 FOR UPDATE'
                );
                $assessmentQuery->execute([$candidate['assessment_id']]);
                $assessment = $assessmentQuery->fetch();

                if (!$assessment || $assessment['status'] !== 'Published') {
                    $db->rollBack();
                    $stats['skipped']++;
                    continue;
                }

                $attemptQuery = $db->prepare(
                    'SELECT id, assessment_id, class_id, student_id,
                            status, deadline_at, exemption_token_id
                     FROM assessment_attempts
                     WHERE id = ? AND assessment_id = ?
                     LIMIT 1 FOR UPDATE'
                );

                $attemptQuery->execute([
                    $candidate['id'],
                    $assessment['id'],
                ]);
                $attempt = $attemptQuery->fetch();

                if (!$attempt || $attempt['status'] !== 'InProgress') {
                    $db->rollBack();
                    $stats['skipped']++;
                    continue;
                }

                $attempt['end_at'] = $assessment['end_at'];
                $attempt['closed_at'] = $assessment['closed_at'];

                $now = new DateTimeImmutable('now', $timezone);
                $deadline = new DateTimeImmutable(
                    $attempt['deadline_at'],
                    $timezone
                );

                $access = resolveAssessmentAttemptAccess(
                    $db,
                    $attempt,
                    $attempt['student_id'],
                    $timezone
                );

                if (!$access['closed'] &&
                    $now < $deadline &&
                    $now < $access['end']) {
                    $db->rollBack();
                    $stats['skipped']++;
                    continue;
                }

                $questionQuery = $db->prepare(
                    'SELECT q.id, q.question_type, q.correct_answer,
                            q.points, ans.response
                     FROM assessment_questions AS q
                     LEFT JOIN attempt_answers AS ans
                        ON ans.question_id = q.id
                       AND ans.attempt_id = ?
                     WHERE q.assessment_id = ?
                     ORDER BY q.position'
                );

                $questionQuery->execute([
                    $attempt['id'],
                    $assessment['id'],
                ]);

                $grade = gradeAssessmentAnswers(
                    $questionQuery->fetchAll(),
                    $assessment['scoring'],
                    $assessment['uniform_points']
                );

                $submit = $db->prepare(
                    'UPDATE assessment_attempts
                     SET status = ?, submitted_at = ?,
                         score = ?, total_points = ?, correct_count = ?
                     WHERE id = ? AND status = ?'
                );

                $submit->execute([
                    'Submitted',
                    $now->format('Y-m-d H:i:s'),
                    $grade['score'],
                    $grade['total'],
                    $grade['correct_count'],
                    $attempt['id'],
                    'InProgress',
                ]);

                $changed = $submit->rowCount();

                if ($changed === 1) {
                    recordActivity(
                        $db,
                        $attempt['student_id'],
                        'Assessment automatically submitted',
                        'Server finalized assessment: '
                            . $assessment['title']
                            . ' | Attempt ID: ' . $attempt['id']
                    );
                }

                $db->commit();

                if ($changed === 1) {
                    $stats['submitted']++;
                } else {
                    $stats['skipped']++;
                }
            } catch (Throwable $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                $stats['errors'][] = [
                    'attempt_id' => $candidate['id'],
                    'message' => $error->getMessage(),
                ];
            }
        }

        return $stats;
    } finally {
        try {
            $db->query(
                "SELECT RELEASE_LOCK('paezhub_deadline_worker')"
            );
        } catch (Throwable $error) {
            // A lost connection also releases its advisory lock.
        }
    }
}