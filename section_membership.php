<?php

function studentSectionDetails(
    PDO $db,
    string $studentId,
    bool $lock = false
): ?array {
    $query = $db->prepare(
        "SELECT
            membership.section_id,
            membership.verification_status,
            membership.membership_version,
            membership.requested_at,
            membership.verified_at,
            sec.name AS section,
            sec.grade,
            sec.deleted_at,
            strand.name AS strand,
            strand.is_active,
            adviser.role AS adviser_role,
            adviser.suspended_at,
            adviser.deleted_at AS adviser_deleted_at,
            CONCAT_WS(
                ' ',
                NULLIF(adviser.first_name, ''),
                NULLIF(adviser.middle_name, ''),
                NULLIF(adviser.last_name, ''),
                NULLIF(adviser.name_suffix, '')
            ) AS adviser_name
         FROM student_section_memberships AS membership
         INNER JOIN official_sections AS sec
            ON sec.id = membership.section_id
         INNER JOIN strands AS strand
            ON strand.id = sec.strand_id
         INNER JOIN users AS adviser
            ON adviser.id = sec.adviser_id
         WHERE membership.student_id = ?
         LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
    );

    $query->execute([$studentId]);
    $row = $query->fetch();

    if (!$row) {
        return null;
    }

    $available =
        $row['deleted_at'] === null &&
        (bool) $row['is_active'] &&
        $row['adviser_role'] === 'Admin' &&
        $row['suspended_at'] === null &&
        $row['adviser_deleted_at'] === null;

    $verified = $row['verification_status'] === 'Verified';

    return [
        'section_id' => $row['section_id'],
        'grade' => $row['grade'],
        'strand' => $row['strand'],
        'section' => $row['section'],
        'adviser_name' => $row['adviser_name'],
        'verification_status' => $row['verification_status'],
        'membership_version' => (int) $row['membership_version'],
        'requested_at' => $row['requested_at'],
        'verified_at' => $row['verified_at'],
        'section_available' => $available,
        'can_join_classes' => $available && $verified,
        'status_label' => !$available
            ? 'Section unavailable'
            : ($verified
                ? 'Verified Section Student'
                : 'Pending verification'),
    ];
}

function studentAcademicDetails(
    PDO $db,
    string $studentId
): ?array {
    $official = studentSectionDetails($db, $studentId);

    if ($official) {
        return $official;
    }

    // Preserve older academic details without automatically verifying them.
    $query = $db->prepare(
        'SELECT grade, strand, section
         FROM student_academic_details
         WHERE user_id = ?
         LIMIT 1'
    );
    $query->execute([$studentId]);
    $legacy = $query->fetch();

    if (!$legacy) {
        return null;
    }

    return array_merge($legacy, [
        'section_id' => null,
        'verification_status' => 'Pending',
        'membership_version' => 0,
        'adviser_name' => '',
        'can_join_classes' => false,
        'section_available' => false,
        'status_label' => 'Choose your official section',
    ]);
}