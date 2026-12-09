<?php
require_once __DIR__ . '/config/doctor-auth.php';
require_once __DIR__ . '/config/db.php';

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayTime($time) {
    return date('g:i A', strtotime($time));
}

$doctorId = (int)$_SESSION['user_id'];
require_once __DIR__ . '/config/academic-semester.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Section setup is managed in the Admin Portal.');
}
$activeTerm = activeAcademicSemester($pdo);
$semester = $activeTerm['semester'] ?? '';
$academicYear = $activeTerm['academic_year'] ?? '';

// Doctor's existing sections
$list = $pdo->prepare("
    SELECT
        cs.id,
        cs.section_number,
        cs.capacity,
        c.course_code,
        c.course_name,
        (
            SELECT COUNT(*)
            FROM enrollments e
            WHERE e.section_id = cs.id
        ) AS enrolled_count
    FROM course_sections cs
    INNER JOIN courses c ON c.id = cs.course_id
    WHERE cs.doctor_id = ?
      AND cs.semester = ?
      AND cs.academic_year = ?
    ORDER BY c.course_code, cs.section_number
");

$list->execute([$doctorId, $semester, $academicYear]);
$offerings = $list->fetchAll(PDO::FETCH_ASSOC);

// Weekly meeting schedules
$meetingList = $pdo->prepare("
    SELECT
        sm.section_id,
        sm.day_of_week,
        sm.start_time,
        sm.end_time,
        sm.room
    FROM section_meetings sm
    INNER JOIN course_sections cs
        ON cs.id = sm.section_id
    WHERE cs.doctor_id = ?
      AND cs.semester = ?
      AND cs.academic_year = ?
    ORDER BY
        FIELD(
            sm.day_of_week,
            'Sunday', 'Monday', 'Tuesday',
            'Wednesday', 'Thursday', 'Friday', 'Saturday'
        ),
        sm.start_time
");

$meetingList->execute([$doctorId, $semester, $academicYear]);

$bySection = [];

foreach ($meetingList->fetchAll(PDO::FETCH_ASSOC) as $meeting) {
    $bySection[(int)$meeting['section_id']][] = $meeting;
}
?>

<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Assigned Sections - Smart University</title>
<link rel="stylesheet" href="css/style.css">
<link rel="stylesheet" href="css/admin.css">
<link rel="stylesheet" href="css/registration-admin.css">
</head>
<body class="dashboard-page">
<main class="student-dashboard">
<a href="doctor-dashboard.php">Doctor Dashboard</a>
<section class="student-welcome"><div class="student-welcome-content"><h1>Assigned Sections</h1>
<p><?= h(trim($semester . ' ' . $academicYear) ?: 'No active semester') ?></p></div></section>
<section class="student-dashboard-services">
<?php if (!$offerings): ?><p>You have no assigned sections this semester.</p><?php endif ?>
<div class="registration-scroll"><table class="registration-table">
<thead><tr><th>Course</th><th>Section</th><th>Weekly schedule</th><th>Enrollment</th><th>Academic tools</th></tr></thead>
<tbody>
<?php foreach ($offerings as $section): ?>
<tr><td><?= h($section['course_code'] . ' ' . $section['course_name']) ?></td><td><?= h($section['section_number']) ?></td>
<td><?php foreach ($bySection[$section['id']] ?? [] as $meeting): ?>
<div><?= h($meeting['day_of_week'] . ' ' . displayTime($meeting['start_time']) . ' ? ' . displayTime($meeting['end_time']) . ' ' . $meeting['room']) ?></div>
<?php endforeach ?></td><td><?= (int) $section['enrolled_count'] ?> / <?= (int) $section['capacity'] ?></td>
<td><a href="doctor-students.php?section=<?= (int) $section['id'] ?>">Roster</a>
<a href="attendance.php?section_id=<?= (int) $section['id'] ?>">Attendance</a>
<a href="manage-grades.php?section_id=<?= (int) $section['id'] ?>">Grades</a>
<a href="manage-assignments.php">Assignments</a></td></tr>
<?php endforeach ?>
</tbody></table></div></section></main>
</body></html>
