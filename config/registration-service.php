<?php
require_once __DIR__ . '/academic-semester.php';

const REGISTRATION_DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

function registrationQuery(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $query = $pdo->prepare($sql);
    $query->execute($params);
    return $query;
}

function registrationId($value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        throw new DomainException('Select a valid record.');
    }
    return $id;
}

function registrationLimit(string $name): ?int
{
    return filter_var(getenv($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
}

function registrationSection(PDO $pdo, array $term, int $id): array
{
    $row = registrationQuery($pdo, 'SELECT s.*, c.course_code, c.course_name, c.credit_hours
        FROM course_sections s JOIN courses c ON c.id = s.course_id
        WHERE s.id = ? AND s.semester = ? AND s.academic_year = ? FOR UPDATE',
        [$id, $term['semester'], $term['academic_year']])->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new DomainException('That section does not belong to the selected semester.');
    }
    return $row;
}

function registrationTime(string $value): string
{
    return strlen($value) === 5 ? $value . ':00' : $value;
}

function registrationOverlap(array $a, array $b): bool
{
    return $a['day_of_week'] === $b['day_of_week']
        && registrationTime($a['start_time']) < registrationTime($b['end_time'])
        && registrationTime($a['end_time']) > registrationTime($b['start_time']);
}

function registrationChange(PDO $pdo, array $term, string $action, int $studentId, int $sectionId, ?int $targetId = null): array
{
    // Callers hold the semester row lock before performing any enrollment reads or writes.
    if (empty($term['can_register'])) {
        throw new DomainException('Course registration is closed.');
    }
    $student = registrationQuery($pdo, "SELECT id, major_id FROM users
        WHERE id = ? AND role = 'student' AND is_active = 1 FOR UPDATE", [$studentId])->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        throw new DomainException('Select an active student.');
    }
    $section = registrationSection($pdo, $term, $sectionId);
    $before = null;
    if ($action !== 'register') {
        $before = registrationQuery($pdo, 'SELECT * FROM enrollments
            WHERE student_id = ? AND section_id = ? FOR UPDATE', [$studentId, $sectionId])->fetch(PDO::FETCH_ASSOC);
        if (!$before) {
            throw new DomainException('Registration not found.');
        }
        $protected = registrationQuery($pdo, 'SELECT
            EXISTS(SELECT 1 FROM grades WHERE enrollment_id = ?)
            OR EXISTS(SELECT 1 FROM student_component_grades WHERE enrollment_id = ?)
            OR EXISTS(SELECT 1 FROM attendance a JOIN class_sessions cs ON cs.id = a.session_id
                WHERE cs.section_id = ? AND a.student_id = ?)
            OR EXISTS(SELECT 1 FROM submissions sub JOIN assignments a ON a.id = sub.assignment_id
                WHERE a.section_id = ? AND sub.student_id = ?)',
            [$before['id'], $before['id'], $sectionId, $studentId, $sectionId, $studentId])->fetchColumn();
        if ($protected) {
            throw new DomainException('This registration has protected academic records.');
        }
    }

    if ($action === 'drop') {
        registrationQuery($pdo, 'DELETE FROM enrollments WHERE id = ?', [$before['id']]);
        return [$before, null];
    }

    $destination = $action === 'transfer' ? registrationSection($pdo, $term, $targetId ?? 0) : $section;
    $destinationId = (int) $destination['id'];
    $courseId = (int) $destination['course_id'];
    if ($action === 'transfer' && ($destinationId === $sectionId || $courseId !== (int) $section['course_id'])) {
        throw new DomainException('Choose a different section of the same course.');
    }
    if (!registrationQuery($pdo, 'SELECT 1 FROM course_offerings WHERE semester_id = ? AND course_id = ?',
        [$term['id'], $courseId])->fetchColumn()) {
        throw new DomainException('This course is not offered in the selected semester.');
    }
    if (!registrationQuery($pdo, 'SELECT 1 FROM major_courses WHERE major_id = ? AND course_id = ?',
        [$student['major_id'], $courseId])->fetchColumn()) {
        throw new DomainException('This course is outside the student’s study plan.');
    }
    if (registrationQuery($pdo, 'SELECT 1 FROM enrollments e JOIN grades g ON g.enrollment_id = e.id
        WHERE e.student_id = ? AND e.course_id = ? AND g.final_mark >= 60 LIMIT 1',
        [$studentId, $courseId])->fetchColumn()) {
        throw new DomainException('The student has already passed this course.');
    }
    $current = registrationQuery($pdo, 'SELECT e.id, e.course_id, c.credit_hours FROM enrollments e
        JOIN course_sections s ON s.id = e.section_id JOIN courses c ON c.id = e.course_id
        WHERE e.student_id = ? AND s.semester = ? AND s.academic_year = ? AND e.id <> ?',
        [$studentId, $term['semester'], $term['academic_year'], $before['id'] ?? 0])->fetchAll(PDO::FETCH_ASSOC);
    if (in_array($courseId, array_map('intval', array_column($current, 'course_id')), true)) {
        throw new DomainException('The student is already registered for this course this semester.');
    }
    $limit = registrationLimit('PORTAL_REGISTRATION_CREDIT_LIMIT');
    if ($limit && array_sum(array_column($current, 'credit_hours')) + (int) $destination['credit_hours'] > $limit) {
        throw new DomainException("This registration exceeds the $limit credit-hour limit.");
    }
    if (!registrationQuery($pdo, 'SELECT 1 FROM section_meetings WHERE section_id = ? LIMIT 1', [$destinationId])->fetchColumn()) {
        throw new DomainException('This section has no scheduled meetings.');
    }
    $conflict = registrationQuery($pdo, 'SELECT c.course_code, s.section_number, m.day_of_week, m.start_time, m.end_time
        FROM enrollments e JOIN course_sections s ON s.id = e.section_id JOIN courses c ON c.id = s.course_id
        JOIN section_meetings m ON m.section_id = s.id JOIN section_meetings n
        ON n.day_of_week = m.day_of_week AND n.start_time < m.end_time AND n.end_time > m.start_time
        WHERE n.section_id = ? AND e.student_id = ? AND e.id <> ? AND s.semester = ? AND s.academic_year = ? LIMIT 1',
        [$destinationId, $studentId, $before['id'] ?? 0, $term['semester'], $term['academic_year']])->fetch(PDO::FETCH_ASSOC);
    if ($conflict) {
        throw new DomainException('Schedule conflict with ' . registrationMeetingLabel($conflict) . '.');
    }
    if ((int) registrationQuery($pdo, 'SELECT COUNT(*) FROM enrollments WHERE section_id = ?', [$destinationId])->fetchColumn()
        >= (int) $destination['capacity']) {
        throw new DomainException('This section is full.');
    }
    if ($before) {
        registrationQuery($pdo, 'UPDATE enrollments SET section_id = ? WHERE id = ?', [$destinationId, $before['id']]);
        return [$before, array_replace($before, ['section_id' => $destinationId])];
    }
    registrationQuery($pdo, 'INSERT INTO enrollments (student_id, course_id, section_id) VALUES (?, ?, ?)',
        [$studentId, $courseId, $destinationId]);
    return [null, ['id' => (int) $pdo->lastInsertId(), 'student_id' => $studentId, 'course_id' => $courseId, 'section_id' => $destinationId]];
}

function registrationMeetingLabel(array $row): string
{
    return $row['course_code'] . ', section ' . $row['section_number'] . ', ' . $row['day_of_week'] . ' '
        . substr($row['start_time'], 0, 5) . '–' . substr($row['end_time'], 0, 5);
}
