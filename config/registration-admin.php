<?php
require_once __DIR__ . '/registration-service.php';

function registrationTerm(PDO $pdo, int $id): array
{
    $term = registrationQuery($pdo, 'SELECT a.*, ' . academicRegistrationCondition() . ' AS can_register,
        CURRENT_DATE() AS today FROM academic_semesters a WHERE id = ? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
    if (!$term || $term['archived_at'] || ($term['end_date'] && $term['end_date'] < $term['today'])) {
        throw new DomainException('Select a semester that has not ended or been archived.');
    }
    return $term;
}

function registrationOffer(PDO $pdo, array $term, int $course, bool $reuse = false): void
{
    if (!registrationQuery($pdo, 'SELECT 1 FROM courses WHERE id = ? FOR UPDATE', [$course])->fetchColumn()) {
        throw new DomainException('Select an existing catalog course.');
    }
    $existing = registrationQuery($pdo, 'SELECT id FROM course_offerings WHERE semester_id = ? AND course_id = ?',
        [$term['id'], $course])->fetchColumn();
    if ($existing) {
        if ($reuse) {
            return;
        }
        throw new DomainException('A selected course is already offered for this semester.');
    }
    registrationQuery($pdo, 'INSERT INTO course_offerings (semester_id, course_id, created_by) VALUES (?, ?, ?)', [$term['id'], $course, $_SESSION['user_id']]);
    adminAudit($pdo, 'offer', 'course_offerings', (int) $pdo->lastInsertId(), null,
        ['semester_id' => $term['id'], 'course_id' => $course]);
}

function registrationInstructorSql(): string
{
    return "SELECT c.id AS course_id, u.id, u.full_name FROM doctor_course_permissions p
        JOIN courses c ON c.id = p.course_id JOIN users u ON u.id = p.doctor_id
        WHERE u.role = 'doctor' AND u.is_active = 1 AND (
        NOT EXISTS (SELECT 1 FROM major_courses mc JOIN majors m ON m.id = mc.major_id
            WHERE mc.course_id = c.id AND m.department_id IS NOT NULL)
        OR EXISTS (SELECT 1 FROM major_courses mc JOIN majors m ON m.id = mc.major_id
            WHERE mc.course_id = c.id AND m.department_id = u.department_id))";
}

function registrationSaveSection(PDO $pdo, array $term, array $input, ?int $id): int
{
    $before = $id ? registrationSection($pdo, $term, $id) : null;
    $course = $before ? (int) $before['course_id'] : registrationId($input['course_id'] ?? null);
    $doctor = registrationId($input['doctor_id'] ?? null);
    $capacity = filter_var($input['capacity'] ?? null, FILTER_VALIDATE_INT);
    $number = registrationId($input['section_number'] ?? null);
    if ($number > 2147483647 || !$capacity || $capacity < 1 || $capacity > 500) {
        throw new DomainException('Enter a valid section number and a capacity between 1 and 500.');
    }
    if (!registrationQuery($pdo, 'SELECT id FROM course_offerings WHERE semester_id = ? AND course_id = ?',
        [$term['id'], $course])->fetchColumn()) {
        throw new DomainException('Offer this course before adding sections.');
    }
    if (!registrationQuery($pdo, registrationInstructorSql() . ' AND c.id = ? AND u.id = ? FOR UPDATE',
        [$course, $doctor])->fetchColumn()) {
        throw new DomainException('Select an active instructor authorized to teach this course in an eligible department.');
    }
    $termKeys = [$term['semester'], $term['academic_year']];
    if (registrationQuery($pdo, 'SELECT 1 FROM course_sections WHERE semester = ? AND academic_year = ?
        AND course_id = ? AND section_number = ? AND id <> ? LIMIT 1', [...$termKeys, $course, $number, $id ?? 0])->fetchColumn()) {
        throw new DomainException('This course already has section ' . $number . ' in the selected semester.');
    }
    $inputMeetings = $input['meetings'] ?? [];
    if (!is_array($inputMeetings) || count($inputMeetings) < 1 || count($inputMeetings) > 14) {
        throw new DomainException('Enter between 1 and 14 weekly meetings.');
    }
    if ($id && (int) registrationQuery($pdo, 'SELECT COUNT(*) FROM enrollments WHERE section_id = ?', [$id])->fetchColumn() > $capacity) {
        throw new DomainException('Capacity cannot be lower than current enrollment.');
    }
    $meetings = [];
    foreach ($inputMeetings as $meeting) {
        if (!is_array($meeting)) {
            throw new DomainException('Enter complete meeting details.');
        }
        $row = [];
        foreach (['day_of_week', 'start_time', 'end_time', 'room'] as $field) {
            $value = $meeting[$field] ?? '';
            $row[$field] = is_string($value) ? trim($value) : '';
        }
        if (!in_array($row['day_of_week'], REGISTRATION_DAYS, true) || !$row['room'] || strlen($row['room']) > 50
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $row['start_time'])
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $row['end_time'])
            || $row['start_time'] >= $row['end_time']) {
            throw new DomainException('Enter a valid day, room, and increasing times for every meeting.');
        }
        foreach ($meetings as $previous) {
            if (registrationOverlap($previous, $row)) {
                throw new DomainException('Two meetings overlap on ' . $row['day_of_week'] . '.');
            }
        }
        $meetings[] = $row;
    }

    $otherMeetings = registrationQuery($pdo, 'SELECT c.course_code, s.section_number, s.doctor_id, m.*,
        EXISTS(SELECT 1 FROM enrollments a JOIN enrollments b ON a.student_id = b.student_id
            WHERE a.section_id = ? AND b.section_id = s.id) AS shared_student
        FROM section_meetings m JOIN course_sections s ON s.id = m.section_id JOIN courses c ON c.id = s.course_id
        WHERE s.semester = ? AND s.academic_year = ? AND s.id <> ?', [$id ?? 0, ...$termKeys, $id ?? 0])->fetchAll(PDO::FETCH_ASSOC);
    foreach ($meetings as $meeting) {
        foreach ($otherMeetings as $other) {
            if (!registrationOverlap($meeting, $other)) {
                continue;
            }
            $resource = match (true) {
                (int) $other['doctor_id'] === $doctor => 'The instructor',
                strcasecmp(trim($other['room'] ?? ''), $meeting['room']) === 0 => 'Room ' . $meeting['room'],
                (bool) $other['shared_student'] => 'An enrolled student',
                default => null,
            };
            if ($resource) {
                throw new DomainException($resource . ' has a conflict with ' . registrationMeetingLabel($other) . '.');
            }
        }
    }
    if ($before) {
        $before['meetings'] = registrationQuery($pdo, 'SELECT day_of_week, start_time, end_time, room
            FROM section_meetings WHERE section_id = ?', [$id])->fetchAll(PDO::FETCH_ASSOC);
        registrationQuery($pdo, 'UPDATE course_sections SET doctor_id = ?, section_number = ?, capacity = ? WHERE id = ?',
            [$doctor, $number, $capacity, $id]);
        registrationQuery($pdo, 'DELETE FROM section_meetings WHERE section_id = ?', [$id]);
    } else {
        registrationQuery($pdo, 'INSERT INTO course_sections (course_id, doctor_id, section_number, semester, academic_year, capacity)
            VALUES (?, ?, ?, ?, ?, ?)', [$course, $doctor, $number, ...$termKeys, $capacity]);
        $id = (int) $pdo->lastInsertId();
    }
    foreach ($meetings as $meeting) {
        registrationQuery($pdo, 'INSERT INTO section_meetings (section_id, day_of_week, start_time, end_time, room)
            VALUES (?, ?, ?, ?, ?)', [$id, ...array_values($meeting)]);
    }
    adminAudit($pdo, $before ? 'update' : 'create', 'course_sections', $id, $before, [
        'course_id' => $course, 'semester_id' => $term['id'], 'doctor_id' => $doctor, 'section_number' => $number,
        'capacity' => $capacity, 'meetings' => $meetings,
    ]);
    return $id;
}

function registrationDeleteSection(PDO $pdo, array $term, int $id): void
{
    $section = registrationSection($pdo, $term, $id);
    foreach (['enrollments', 'class_sessions', 'assignments', 'grade_components'] as $table) {
        if (registrationQuery($pdo, "SELECT 1 FROM $table WHERE section_id = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
            throw new DomainException('Section ' . $section['section_number'] . ' has protected registrations or academic records.');
        }
    }
    $section['meetings'] = registrationQuery($pdo, 'SELECT day_of_week, start_time, end_time, room
        FROM section_meetings WHERE section_id = ?', [$id])->fetchAll(PDO::FETCH_ASSOC);
    registrationQuery($pdo, 'DELETE FROM section_meetings WHERE section_id = ?', [$id]);
    registrationQuery($pdo, 'DELETE FROM course_sections WHERE id = ?', [$id]);
    adminAudit($pdo, 'delete', 'course_sections', $id, $section, null);
}

function registrationOccupancy(array $section): array
{
    $count = (int) $section['registered'];
    $capacity = (int) $section['capacity'];
    $percent = $capacity > 0 ? 100 * $count / $capacity : 0;
    $status = match (true) {
        $count === 0 => 'Empty',
        $count >= $capacity => 'Full',
        $percent >= 90 => 'Nearly Full',
        default => 'Available',
    };
    return [max(0, $capacity - $count), $percent, $status];
}
