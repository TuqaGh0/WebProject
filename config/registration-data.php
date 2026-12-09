<?php
function regUrl(array $changes = []): string
{
    return 'admin-registration.php?' . http_build_query(array_filter(array_replace($_GET, $changes),
        static fn($value) => is_scalar($value) && $value !== ''));
}

function regTable(array $headers, array $rows): void
{
    if (!$rows) {
        echo '<p class="reg-empty">No matching records.</p>';
        return;
    }
    echo '<div class="registration-scroll"><table class="registration-table"><thead><tr>';
    foreach ($headers as $header) {
        echo '<th scope="col">', adminEscape($header), '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $cell) {
            echo '<td>', nl2br(adminEscape($cell)), '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function regScheduleText(array $meetings): string
{
    return implode("\n", array_map(static fn($m) => $m['day_of_week'] . ' ' . substr($m['start_time'], 0, 5) .
        '–' . substr($m['end_time'], 0, 5) . ' · ' . ($m['room'] ?: 'Room unassigned'), $meetings));
}

function regTermLabel(array $term): string
{
    return $term['semester'] . ' Semester · ' . $term['academic_year'];
}

function regSelect(string $name, string $label, array $options, $selected, bool $required = false): void
{
    echo '<label>', adminEscape($label), '<select name="', adminEscape($name), '"', $required ? ' required' : '',
        '><option value="">', $required ? 'Select ' . adminEscape(strtolower($label)) : 'All', '</option>';
    foreach ($options as $key => $caption) {
        echo '<option value="', adminEscape($key), '"', (string) $key === (string) $selected ? ' selected' : '', '>',
            adminEscape($caption), '</option>';
    }
    echo '</select></label>';
}

$filters = [];
foreach (['faculty', 'department', 'major', 'course', 'doctor', 'room', 'day', 'status', 'occupancy', 'offered', 'study', 'q',
    'student_q', 'student_faculty', 'student_major'] as $name) {
    $filters[$name] = trim(substr(filter_input(INPUT_GET, $name) ?? '', 0, 100));
}
$sectionId = (int) filter_input(INPUT_GET, 'section', FILTER_VALIDATE_INT);
$studentId = (int) filter_input(INPUT_GET, 'student', FILTER_VALIDATE_INT);
$editId = (int) filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
$sourceId = (int) filter_input(INPUT_GET, 'source', FILTER_VALIDATE_INT);
$createCourse = (int) filter_input(INPUT_GET, 'create', FILTER_VALIDATE_INT);
$page = max(1, (int) filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT));

$catalog = $sections = $meetings = $rooms = $sectionData = $roster = $details = $workload = $copySections = $copyCourses = [];
$studentSchedule = $studentMatches = $studentRecord = $analytics = $counts = $termTotals = [];
$faculties = $departments = $majors = $teachers = $courses = [];
$overviewStatus = '';
$meetingParams = $term ? [$term['semester'], $term['academic_year']] : ['', ''];
$sourceTerm = $terms[$sourceId] ?? null;
if ($term) {
    $overviewStatus = match (true) {
        (bool) $readonly => 'Ended',
        (bool) $term['can_register'] => 'Open',
        $term['registration_end'] && $term['registration_end'] < $term['today'] => 'Ended',
        $term['registration_start'] && $term['registration_start'] > $term['today'] => 'Scheduled',
        default => 'Closed',
    };
    foreach (['faculties' => 'faculty_name', 'departments' => 'department_name', 'majors' => 'major_name'] as $table => $column) {
        $$table = adminQuery($pdo, "SELECT id, $column FROM $table ORDER BY $column")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $teachers = adminQuery($pdo, "SELECT id, full_name FROM users WHERE role = 'doctor' ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $courses = adminQuery($pdo, "SELECT c.id, CONCAT(c.course_code, ' · ', c.course_name) FROM course_offerings o
        JOIN courses c ON c.id = o.course_id WHERE o.semester_id = ? ORDER BY c.course_code", [$termId])->fetchAll(PDO::FETCH_KEY_PAIR);
    $plan = [];
    $planParams = [];
    foreach (['faculty' => 'm.faculty_id', 'department' => 'm.department_id', 'major' => 'm.id', 'study' => 'mc.study_year'] as $filter => $column) {
        if ($filters[$filter] !== '') {
            $plan[] = "$column = ?";
            $planParams[] = $filters[$filter];
        }
    }
    $planSql = $plan ? ' AND EXISTS (SELECT 1 FROM major_courses mc JOIN majors m ON m.id = mc.major_id
        WHERE mc.course_id = c.id AND ' . implode(' AND ', $plan) . ')' : '';
    if ($view === 'overview') {
        $counts = adminQuery($pdo, 'SELECT COUNT(*) AS sections, COUNT(DISTINCT s.doctor_id) AS instructors,
            COALESCE(SUM(s.capacity), 0) AS capacity, COALESCE(SUM(COALESCE(e.total, 0)), 0) AS registrations,
            COALESCE(SUM(GREATEST(s.capacity - COALESCE(e.total, 0), 0)), 0) AS available,
            COALESCE(SUM(COALESCE(e.total, 0) >= s.capacity AND COALESCE(e.total, 0) > 0), 0) AS full,
            COALESCE(SUM(e.total IS NULL), 0) AS empty
            FROM course_sections s LEFT JOIN (SELECT section_id, COUNT(*) AS total FROM enrollments GROUP BY section_id) e ON e.section_id = s.id
            WHERE s.semester = ? AND s.academic_year = ?', $meetingParams)->fetch(PDO::FETCH_ASSOC);
        $counts['unique'] = adminQuery($pdo, 'SELECT COUNT(DISTINCT e.student_id) FROM enrollments e JOIN course_sections s ON s.id = e.section_id
            WHERE s.semester = ? AND s.academic_year = ?', $meetingParams)->fetchColumn();
        $counts['offered'] = count($courses);
        $counts['occupancy'] = $counts['capacity'] ? 100 * $counts['registrations'] / $counts['capacity'] : 0;
    }
    $base = 'SELECT s.*, c.course_code, c.course_name, c.credit_hours, u.full_name AS instructor,
        (SELECT COUNT(*) FROM enrollments e WHERE e.section_id = s.id) AS registered
        FROM course_sections s JOIN courses c ON c.id = s.course_id LEFT JOIN users u ON u.id = s.doctor_id
        WHERE s.semester = ? AND s.academic_year = ?';
    $params = [...$meetingParams, ...$planParams];
    $query = $base . ($view === 'workload' ? '' : $planSql);
    if ($view === 'workload') {
        $params = $meetingParams;
    }
    foreach (['course' => 's.course_id', 'doctor' => 's.doctor_id'] as $filter => $column) {
        if ($filters[$filter] !== '') {
            $query .= " AND $column = ?";
            $params[] = $filters[$filter];
        }
    }
    if ($filters['q'] !== '') {
        $query .= " AND CONCAT_WS(' ', c.course_code, c.course_name, u.full_name, s.section_number) LIKE ?";
        $params[] = '%' . $filters['q'] . '%';
    }
    if ($filters['room'] !== '' || $filters['day'] !== '') {
        $query .= ' AND EXISTS (SELECT 1 FROM section_meetings m WHERE m.section_id = s.id';
        foreach (['room' => 'room', 'day' => 'day_of_week'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query .= " AND m.$column = ?";
                $params[] = $filters[$filter];
            }
        }
        $query .= ')';
    }
    if ($view === 'students' && $studentId) {
        $query .= ' AND (EXISTS (SELECT 1 FROM users st JOIN major_courses mc ON mc.major_id = st.major_id
            JOIN course_offerings o ON o.course_id = mc.course_id WHERE st.id = ? AND mc.course_id = s.course_id
            AND o.semester_id = ?) OR EXISTS (SELECT 1 FROM enrollments e WHERE e.section_id = s.id AND e.student_id = ?))';
        array_push($params, $studentId, $termId, $studentId);
    }
    if (($view === 'students' && $studentId) || in_array($view, ['sections', 'schedule', 'workload', 'analytics', 'recommendations', 'reports'], true)) {
        $sections = adminQuery($pdo, $query . ' ORDER BY c.course_code, s.section_number', $params)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sections as &$section) {
            [$section['available'], $section['percent'], $section['status']] = registrationOccupancy($section);
        }
        unset($section);
        $sections = array_filter($sections, static fn($s) =>
            (!$filters['status'] || $s['status'] === $filters['status']) &&
            (!$filters['occupancy'] || match ($filters['occupancy']) {
                'occupied' => $s['registered'] > 0,
                'seats' => $s['available'] > 0,
                'empty' => $s['registered'] == 0,
                default => false,
            }));
        $sections = array_column($sections, null, 'id');
    }
    if ($sectionId || $editId) {
        $details = adminQuery($pdo, $base . ' AND s.id = ?', [...$meetingParams, $sectionId ?: $editId])->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($details) {
            [$details['available'], $details['percent'], $details['status']] = registrationOccupancy($details);
        }
    }
    if ($view === 'copy' && $sourceTerm && $sourceId !== $termId) {
        $copySections = adminQuery($pdo, $base . ' ORDER BY c.course_code, s.section_number',
            [$sourceTerm['semester'], $sourceTerm['academic_year']])->fetchAll(PDO::FETCH_ASSOC);
        $copyCourses = adminQuery($pdo, "SELECT c.id, CONCAT(c.course_code, ' · ', c.course_name) FROM course_offerings o
            JOIN courses c ON c.id = o.course_id WHERE o.semester_id = ? ORDER BY c.course_code", [$sourceId])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    $meetingSections = $view === 'sections' ? array_slice($sections, ($page - 1) * 30, 30, true) : $sections;
    $meetingIds = array_unique(array_merge(array_keys($meetingSections), $details ? [$details['id']] : [], array_column($copySections, 'id')));
    if ($meetingIds && $view !== 'offerings') {
        $marks = implode(',', array_fill(0, count($meetingIds), '?'));
        foreach (adminQuery($pdo, "SELECT section_id, day_of_week, start_time, end_time, room FROM section_meetings
            WHERE section_id IN ($marks) ORDER BY FIELD(day_of_week,'Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'), start_time",
            array_values($meetingIds)) as $meeting) {
            $meetings[$meeting['section_id']][] = $meeting;
        }
    }
    if (in_array($view, ['sections', 'schedule', 'recommendations', 'reports'], true)) {
        $roomRecords = adminQuery($pdo, 'SELECT m.*, c.course_code, s.section_number, s.doctor_id FROM section_meetings m
            JOIN course_sections s ON s.id = m.section_id JOIN courses c ON c.id = s.course_id
            WHERE s.semester = ? AND s.academic_year = ? AND TRIM(COALESCE(m.room, \'\')) <> \'\'', $meetingParams);
        foreach ($roomRecords as $meeting) {
            if (preg_match('/[\\p{L}\\p{N}]/u', $meeting['room'])) {
                $rooms[strtolower(trim($meeting['room']))][] = $meeting;
            }
        }
        ksort($rooms);
    }

    if (in_array($view, ['offerings', 'reports'], true)) {
        $sql = "SELECT c.id, c.course_code, c.course_name, c.credit_hours, o.id AS offering_id,
            (SELECT GROUP_CONCAT(DISTINCT CONCAT(f.faculty_name, ' / ', m.major_name) ORDER BY m.major_name SEPARATOR ', ')
                FROM major_courses mc JOIN majors m ON m.id = mc.major_id JOIN faculties f ON f.id = m.faculty_id
                WHERE mc.course_id = c.id) AS affiliations,
            COALESCE(a.sections, 0) AS sections, COALESCE(a.capacity, 0) AS capacity,
            COALESCE(a.registered, 0) AS registered, COALESCE(a.available, 0) AS available
            FROM courses c LEFT JOIN course_offerings o ON o.course_id = c.id AND o.semester_id = ?
            LEFT JOIN (SELECT s.course_id, COUNT(*) AS sections, SUM(s.capacity) AS capacity,
                SUM(COALESCE(e.total, 0)) AS registered, SUM(GREATEST(s.capacity - COALESCE(e.total, 0), 0)) AS available
                FROM course_sections s LEFT JOIN (SELECT section_id, COUNT(*) AS total FROM enrollments GROUP BY section_id) e ON e.section_id = s.id
                WHERE s.semester = ? AND s.academic_year = ? GROUP BY s.course_id) a ON a.course_id = c.id
            WHERE 1 = 1" . $planSql;
        $catalogParams = [$termId, ...$meetingParams, ...$planParams];
        if ($filters['q']) {
            $sql .= " AND CONCAT_WS(' ', c.course_code, c.course_name) LIKE ?";
            $catalogParams[] = '%' . $filters['q'] . '%';
        }
        if ($filters['course']) {
            $sql .= ' AND c.id = ?';
            $catalogParams[] = $filters['course'];
        }
        if ($view === 'reports' || $filters['offered'] === 'yes') {
            $sql .= ' AND o.id IS NOT NULL';
        } elseif ($filters['offered'] === 'no') {
            $sql .= ' AND o.id IS NULL';
        }
        $catalogTotal = (int) adminQuery($pdo, "SELECT COUNT(*) FROM ($sql) catalog", $catalogParams)->fetchColumn();
        $offset = ($page - 1) * 30;
        $catalog = adminQuery($pdo, $sql . ' ORDER BY c.course_code' . ($view === 'offerings' ? " LIMIT 30 OFFSET $offset" : ''),
            $catalogParams)->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($view === 'students' || $sectionId || $view === 'reports') {
        $query = 'SELECT e.id, e.student_id, e.course_id, e.section_id, e.enrollment_date, u.full_name, u.student_number,
            c.course_code, c.course_name, c.credit_hours, s.section_number, m.major_name, f.faculty_name,
            d.department_name
            FROM enrollments e JOIN course_sections s ON s.id = e.section_id JOIN courses c ON c.id = s.course_id
            JOIN users u ON u.id = e.student_id LEFT JOIN majors m ON m.id = u.major_id
            LEFT JOIN faculties f ON f.id = m.faculty_id LEFT JOIN departments d ON d.id = m.department_id
            WHERE s.semester = ? AND s.academic_year = ?';
        $rosterParams = $meetingParams;
        if ($sectionId) {
            $query .= ' AND s.id = ?';
            $rosterParams[] = $sectionId;
        } elseif ($view === 'reports') {
            $sectionKeys = array_keys($sections);
            $query .= $sectionKeys ? ' AND s.id IN (' . implode(',', array_fill(0, count($sectionKeys), '?')) . ')' : ' AND 1 = 0';
            array_push($rosterParams, ...$sectionKeys);
        }
        foreach (['student_faculty' => 'm.faculty_id', 'student_major' => 'm.id'] as $filter => $column) {
            if ($filters[$filter]) {
                $query .= " AND $column = ?";
                $rosterParams[] = $filters[$filter];
            }
        }
        if ($filters['student_q']) {
            $query .= " AND CONCAT_WS(' ', u.full_name, u.student_number) LIKE ?";
            $rosterParams[] = '%' . $filters['student_q'] . '%';
        }
        $rosterTotal = (int) adminQuery($pdo, "SELECT COUNT(*) FROM ($query) roster", $rosterParams)->fetchColumn();
        $rosterOffset = ($page - 1) * 30;
        $roster = adminQuery($pdo, $query . ' ORDER BY u.full_name, u.id, c.course_code' .
            ((!isset($_GET['export']) && $view !== 'reports' && !isset($_GET['print'])) ? " LIMIT 30 OFFSET $rosterOffset" : ''), $rosterParams)->fetchAll(PDO::FETCH_ASSOC);
        if ($studentId && $view === 'students') {
            $studentRecord = adminQuery($pdo, "SELECT id, full_name, student_number FROM users WHERE role = 'student' AND id = ?",
                [$studentId])->fetch(PDO::FETCH_ASSOC) ?: [];
            $studentSchedule = adminQuery($pdo, 'SELECT c.course_code, c.course_name, c.credit_hours, s.section_number, s.id
                FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN course_sections s ON s.id = e.section_id
                WHERE e.student_id = ? AND s.semester = ? AND s.academic_year = ? ORDER BY c.course_code',
                [$studentId, ...$meetingParams])->fetchAll(PDO::FETCH_ASSOC);
        }
        $studentLookup = trim(filter_input(INPUT_GET, 'lookup') ?? '');
        if ($view === 'students' && $studentLookup !== '') {
            $studentMatches = adminQuery($pdo, "SELECT id, full_name, student_number, is_active FROM users WHERE role = 'student'
                AND CONCAT_WS(' ', full_name, student_number) LIKE ? ORDER BY full_name LIMIT 30",
                ['%' . $studentLookup . '%'])->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if (in_array($view, ['workload', 'recommendations', 'reports'], true)) {
        $teacherQuery = "SELECT u.id, u.full_name, f.faculty_name, d.department_name FROM users u
            LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN faculties f ON f.id = d.faculty_id WHERE u.role = 'doctor'";
        $teacherParams = [];
        foreach (['faculty' => 'f.id', 'department' => 'd.id', 'doctor' => 'u.id'] as $filter => $column) {
            if ($filters[$filter]) {
                $teacherQuery .= " AND $column = ?";
                $teacherParams[] = $filters[$filter];
            }
        }
        $eligibleWorkload = adminQuery($pdo, $teacherQuery . ' ORDER BY u.full_name', $teacherParams)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($eligibleWorkload as $teacher) {
            $workload[$teacher['id']] = $teacher + ['courses' => [], 'sections' => 0, 'minutes' => 0, 'enrollments' => 0];
        }
        foreach ($sections as $section) {
            $id = $section['doctor_id'];
            if (!isset($workload[$id])) {
                continue;
            }
            $workload[$id]['courses'][$section['course_id']] = true;
            $workload[$id]['sections']++;
            $workload[$id]['enrollments'] += $section['registered'];
            foreach ($meetings[$section['id']] ?? [] as $meeting) {
                $workload[$id]['minutes'] += (strtotime($meeting['end_time']) - strtotime($meeting['start_time'])) / 60;
            }
        }
    }
    if (in_array($view, ['analytics', 'reports'], true)) {
        $keys = array_keys($sections);
        $marks = $keys ? implode(',', array_fill(0, count($keys), '?')) : 'NULL';
        $analytics['unique'] = (int) adminQuery($pdo,
            "SELECT COUNT(DISTINCT student_id) FROM enrollments WHERE section_id IN ($marks)", $keys)->fetchColumn();
        foreach (['Faculty' => 'f.faculty_name', 'Department' => 'd.department_name', 'Major' => 'm.major_name'] as $label => $column) {
            $analytics[$label] = adminQuery($pdo, "SELECT COALESCE($column, 'Unassigned') AS label, COUNT(*) AS total
                FROM enrollments e JOIN users u ON u.id = e.student_id LEFT JOIN majors m ON m.id = u.major_id
                LEFT JOIN faculties f ON f.id = m.faculty_id LEFT JOIN departments d ON d.id = m.department_id
                WHERE e.section_id IN ($marks) GROUP BY $column ORDER BY total DESC, label", $keys)->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $analytics['Course'] = [];
        foreach ($sections as $section) {
            $label = $section['course_code'] . ' ' . $section['course_name'];
            $analytics['Course'][$label] = ($analytics['Course'][$label] ?? 0) + $section['registered'];
        }
        arsort($analytics['Course']);
        $termTotals = adminQuery($pdo, 'SELECT a.academic_year, a.semester, COUNT(e.id), COUNT(DISTINCT e.student_id)
            FROM academic_semesters a LEFT JOIN course_sections s ON s.semester = a.semester AND s.academic_year = a.academic_year
            LEFT JOIN courses c ON c.id = s.course_id LEFT JOIN enrollments e ON e.section_id = s.id
            WHERE 1 = 1' . ($yearFilter !== '' ? ' AND a.academic_year = ?' : '') .
            ($planSql || $filters['course'] ? ' AND (s.id IS NULL OR (1=1' . $planSql .
                ($filters['course'] ? ' AND c.id = ?' : '') . '))' : '') .
            ' GROUP BY a.id, a.academic_year, a.semester, a.start_date ORDER BY a.start_date DESC',
            [...($yearFilter !== '' ? [$yearFilter] : []), ...$planParams, ...($filters['course'] ? [$filters['course']] : [])])->fetchAll(PDO::FETCH_NUM);
    }
}

function regWorkloadStatus(array $row): string
{
    $limit = registrationLimit('PORTAL_WEEKLY_TEACHING_HOURS');
    return match (true) {
        !$row['sections'] => 'Unassigned',
        $limit !== null && $row['minutes'] > 60 * $limit => 'Above configured limit',
        $limit !== null => 'Within configured limit',
        default => 'Assigned',
    };
}
