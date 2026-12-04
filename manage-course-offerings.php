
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
$activeTerm = activeAcademicSemester($pdo);
$semester = $activeTerm['semester'] ?? '';
$academicYear = $activeTerm['academic_year'] ?? '';

$days = [
    'Sunday', 'Monday', 'Tuesday', 'Wednesday',
    'Thursday', 'Friday', 'Saturday'
];

if (empty($_SESSION['offerings_csrf'])) {
    $_SESSION['offerings_csrf'] = bin2hex(random_bytes(32));
}

// Semester information
$semesterStmt = $pdo->prepare("
    SELECT start_date
    FROM academic_semesters
    WHERE semester = ?
      AND academic_year = ?
");

$semesterStmt->execute([$semester, $academicYear]);
$semesterInfo = $semesterStmt->fetch(PDO::FETCH_ASSOC);

$semesterStart = $semesterInfo['start_date'] ?? null;
$today = $pdo->query("SELECT CURRENT_DATE()")->fetchColumn();

$beforeSemester = $semesterStart !== null
    && $today < $semesterStart;

// Courses the doctor is allowed to offer
$courseStmt = $pdo->prepare("
    SELECT
        c.id,
        c.course_code,
        c.course_name,
        c.credit_hours
    FROM doctor_course_permissions p
    INNER JOIN courses c ON c.id = p.course_id
    WHERE p.doctor_id = ?
    ORDER BY c.course_code
");

$courseStmt->execute([$doctorId]);

$allowedCourses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);
$allowedIds = array_map('intval', array_column($allowedCourses, 'id'));

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['offerings_csrf'], $token)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $action = (string)($_POST['action'] ?? '');

    $notice = [
        'type' => 'error',
        'text' => 'Invalid request.'
    ];

    // Cancel section
    if ($action === 'cancel_section') {

        $sectionId = filter_var(
            $_POST['section_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$sectionId) {
            $notice['text'] = 'Invalid section ID.';
        } else {

            try {
                $pdo->beginTransaction();

                // Lock doctor row
                $lock = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE id = ?
                    FOR UPDATE
                ");
                $lock->execute([$doctorId]);

                // Check semester start date again
                $dateCheck = $pdo->prepare("
                    SELECT start_date
                    FROM academic_semesters
                    WHERE semester = ?
                      AND academic_year = ?
                    FOR UPDATE
                ");

                $dateCheck->execute([$semester, $academicYear]);
                $startDate = $dateCheck->fetchColumn();

                $databaseToday = $pdo->query("
                    SELECT CURRENT_DATE()
                ")->fetchColumn();

                if (!$startDate || $databaseToday >= $startDate) {
                    throw new RuntimeException(
                        'Section cancellation is not allowed after the semester starts.'
                    );
                }

                // Make sure the section belongs to this doctor
                $sectionStmt = $pdo->prepare("
                    SELECT
                        id,
                        course_id,
                        section_number,
                        semester,
                        academic_year
                    FROM course_sections
                    WHERE id = ?
                      AND doctor_id = ?
                      AND semester = ?
                      AND academic_year = ?
                    FOR UPDATE
                ");

                $sectionStmt->execute([
                    $sectionId,
                    $doctorId,
                    $semester,
                    $academicYear
                ]);

                $section = $sectionStmt->fetch(PDO::FETCH_ASSOC);

                if (!$section) {
                    throw new RuntimeException(
                        'Section not found or access denied.'
                    );
                }

                // Do not remove sections with academic records
                $recordsStmt = $pdo->prepare("
                    SELECT
                        (
                            SELECT COUNT(*)
                            FROM assignments
                            WHERE section_id = ?
                        )
                        +
                        (
                            SELECT COUNT(*)
                            FROM class_sessions
                            WHERE section_id = ?
                        )
                ");

                $recordsStmt->execute([$sectionId, $sectionId]);

                if ((int)$recordsStmt->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'This section has assignments or attendance sessions and cannot be cancelled.'
                    );
                }

                // Get enrolled students
                $studentsStmt = $pdo->prepare("
                    SELECT student_id
                    FROM enrollments
                    WHERE section_id = ?
                    FOR UPDATE
                ");

                $studentsStmt->execute([$sectionId]);

                $studentIds = array_map(
                    'intval',
                    $studentsStmt->fetchAll(PDO::FETCH_COLUMN)
                );

                $affectedCount = count($studentIds);

                // Save cancellation history
                $historyStmt = $pdo->prepare("
                    INSERT INTO section_cancellations
                    (
                        section_id,
                        course_id,
                        doctor_id,
                        section_number,
                        semester,
                        academic_year,
                        affected_students
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                $historyStmt->execute([
                    $sectionId,
                    $section['course_id'],
                    $doctorId,
                    $section['section_number'],
                    $semester,
                    $academicYear,
                    $affectedCount
                ]);

                $cancellationId = (int)$pdo->lastInsertId();

                // Save affected students
                $saveStudent = $pdo->prepare("
                    INSERT INTO section_cancellation_students
                    (cancellation_id, student_id)
                    VALUES (?, ?)
                ");

                foreach ($studentIds as $studentId) {
                    $saveStudent->execute([
                        $cancellationId,
                        $studentId
                    ]);
                }

                // Remove registrations
                $deleteEnrollments = $pdo->prepare("
                    DELETE FROM enrollments
                    WHERE section_id = ?
                ");
                $deleteEnrollments->execute([$sectionId]);

                // Remove meeting schedule
                $deleteMeetings = $pdo->prepare("
                    DELETE FROM section_meetings
                    WHERE section_id = ?
                ");
                $deleteMeetings->execute([$sectionId]);

                // Remove section
                $deleteSection = $pdo->prepare("
                    DELETE FROM course_sections
                    WHERE id = ?
                      AND doctor_id = ?
                ");

                $deleteSection->execute([
                    $sectionId,
                    $doctorId
                ]);

                if ($deleteSection->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Could not cancel the section.'
                    );
                }

                $pdo->commit();

                $notice = [
                    'type' => 'success',
                    'text' => 'Section cancelled successfully. ' .
                        $affectedCount .
                        ' student registration(s) removed. Cancellation history saved.'
                ];

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e instanceof RuntimeException) {
                    $errorMessage = $e->getMessage();
                } else {
                    error_log(
                        'Section cancellation error: ' . $e->getMessage()
                    );

                    $errorMessage =
                        'Could not cancel the section. Please try again.';
                }

                $notice = [
                    'type' => 'error',
                    'text' => $errorMessage
                ];
            }
        }

    // Create section
    } elseif ($action === 'create_section') {

        $error = '';

        $courseId = filter_var(
            $_POST['course_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $sectionNumber = trim(
            (string)($_POST['section_number'] ?? '')
        );

        $capacity = filter_var(
            $_POST['capacity'] ?? null,
            FILTER_VALIDATE_INT
        );

        $postDays = $_POST['day'] ?? [];
        $starts = $_POST['start_time'] ?? [];
        $ends = $_POST['end_time'] ?? [];
        $rooms = $_POST['room'] ?? [];

        $meetings = [];

        if (!$courseId || !in_array($courseId, $allowedIds, true)) {
            $error = 'You are not authorized to offer this course.';

        } elseif (!preg_match('/^[A-Za-z0-9-]{1,15}$/', $sectionNumber)) {
            $error = 'Invalid section number.';

        } elseif (!$capacity || $capacity < 1 || $capacity > 500) {
            $error = 'Capacity must be between 1 and 500.';

        } elseif (
            !is_array($postDays) ||
            !is_array($starts) ||
            !is_array($ends) ||
            !is_array($rooms) ||
            count($postDays) < 1 ||
            count($postDays) > 14 ||
            count($postDays) !== count($starts) ||
            count($postDays) !== count($ends) ||
            count($postDays) !== count($rooms)
        ) {
            $error = 'Please enter complete meeting details.';

        } else {

            $postDays = array_values($postDays);
            $starts = array_values($starts);
            $ends = array_values($ends);
            $rooms = array_values($rooms);

            foreach ($postDays as $i => $day) {

                $start = (string)$starts[$i];
                $end = (string)$ends[$i];
                $room = trim((string)$rooms[$i]);

                if (
                    !in_array($day, $days, true) ||
                    !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) ||
                    !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) ||
                    $start >= $end ||
                    strlen($room) > 50
                ) {
                    $error = 'Check meeting days, times, and rooms.';
                    break;
                }

                // Prevent overlapping meetings within this section
                foreach ($meetings as $previous) {

                    if (
                        $previous['day'] === $day &&
                        $start < $previous['end'] &&
                        $end > $previous['start']
                    ) {
                        $error = 'Two meetings overlap on ' . $day . '.';
                        break 2;
                    }
                }

                $meetings[] = [
                    'day' => $day,
                    'start' => $start,
                    'end' => $end,
                    'room' => $room
                ];
            }
        }

        if (!$error) {

            try {
                $pdo->beginTransaction();

                $lock = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE id = ?
                    FOR UPDATE
                ");
                $lock->execute([$doctorId]);

                // Recheck course permission
                $permission = $pdo->prepare("
                    SELECT 1
                    FROM doctor_course_permissions
                    WHERE doctor_id = ?
                      AND course_id = ?
                ");

                $permission->execute([$doctorId, $courseId]);

                if (!$permission->fetchColumn()) {
                    throw new RuntimeException(
                        'Course permission is no longer available.'
                    );
                }

                // Prevent duplicate sections
                $duplicate = $pdo->prepare("
                    SELECT 1
                    FROM course_sections
                    WHERE course_id = ?
                      AND section_number = ?
                      AND semester = ?
                      AND academic_year = ?
                ");

                $duplicate->execute([
                    $courseId,
                    $sectionNumber,
                    $semester,
                    $academicYear
                ]);

                if ($duplicate->fetchColumn()) {
                    throw new RuntimeException(
                        'This section number already exists.'
                    );
                }

                // Check doctor's teaching schedule
                $busy = $pdo->prepare("
                    SELECT c.course_code, sm.day_of_week
                    FROM course_sections cs
                    INNER JOIN section_meetings sm
                        ON sm.section_id = cs.id
                    INNER JOIN courses c
                        ON c.id = cs.course_id
                    WHERE cs.doctor_id = ?
                      AND cs.semester = ?
                      AND cs.academic_year = ?
                      AND sm.day_of_week = ?
                      AND sm.start_time < ?
                      AND sm.end_time > ?
                    LIMIT 1
                ");

                foreach ($meetings as $meeting) {

                    $busy->execute([
                        $doctorId,
                        $semester,
                        $academicYear,
                        $meeting['day'],
                        $meeting['end'],
                        $meeting['start']
                    ]);

                    $collision = $busy->fetch(PDO::FETCH_ASSOC);

                    if ($collision) {
                        throw new RuntimeException(
                            'Teaching time conflicts with ' .
                            $collision['course_code'] .
                            ' on ' . $collision['day_of_week'] . '.'
                        );
                    }
                }

                // Create section
                $first = $meetings[0];

                $insert = $pdo->prepare("
                    INSERT INTO course_sections
                    (
                        course_id,
                        doctor_id,
                        section_number,
                        semester,
                        academic_year,
                        capacity,
                        day_of_week,
                        start_time,
                        end_time
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $insert->execute([
                    $courseId,
                    $doctorId,
                    $sectionNumber,
                    $semester,
                    $academicYear,
                    $capacity,
                    $first['day'],
                    $first['start'],
                    $first['end']
                ]);

                $newSectionId = (int)$pdo->lastInsertId();

                // Save all meeting days
                $insertMeeting = $pdo->prepare("
                    INSERT INTO section_meetings
                    (
                        section_id,
                        day_of_week,
                        start_time,
                        end_time,
                        room
                    )
                    VALUES (?, ?, ?, ?, ?)
                ");

                foreach ($meetings as $meeting) {

                    $insertMeeting->execute([
                        $newSectionId,
                        $meeting['day'],
                        $meeting['start'],
                        $meeting['end'],
                        $meeting['room'] !== ''
                            ? $meeting['room']
                            : null
                    ]);
                }

                $pdo->commit();

                $notice = [
                    'type' => 'success',
                    'text' => 'Section created successfully! It is now available to students.'
                ];

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e instanceof RuntimeException) {
                    $error = $e->getMessage();
                } else {
                    error_log(
                        'Course offering error: ' . $e->getMessage()
                    );

                    $error = 'Could not create the section.';
                }
            }
        }

        if ($error) {
            $notice = [
                'type' => 'error',
                'text' => $error
            ];
        }
    }

    $_SESSION['offerings_notice'] = $notice;

    header('Location: manage-course-offerings.php', true, 303);
    exit;
}

// Flash message
$notice = $_SESSION['offerings_notice'] ?? null;
unset($_SESSION['offerings_notice']);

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
        ) AS enrolled_count,
        (
            SELECT COUNT(*)
            FROM assignments a
            WHERE a.section_id = cs.id
        ) AS assignment_count,
        (
            SELECT COUNT(*)
            FROM class_sessions s
            WHERE s.section_id = cs.id
        ) AS session_count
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

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Course Offerings - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f3f6fb;
            font-family: Arial, sans-serif;
            color: #142d50;
        }

        /* Main content */
        .offering-main {
            max-width: 1150px;
            margin: 34px auto;
            padding: 0 20px 55px;
        }

        .offering-hero {
            background: linear-gradient(120deg, #142d50, #2463b4);
            border-radius: 18px;
            color: white;
            padding: 34px;
            margin-bottom: 26px;
            text-align: center;
        }

        .offering-hero h1 {
            margin: 0 0 12px;
            font-size: 30px;
            color: white;
        }

        .offering-hero p {
            margin: 0;
            color: #e5edfa;
        }

        .offering-card {
            background: white;
            border-radius: 16px;
            padding: 26px;
            margin-bottom: 24px;
            box-shadow: 0 5px 22px #152d4d10;
        }

        .offering-card h2 {
            margin: 0 0 8px;
            font-size: 22px;
            color: #2463b4;
            text-align: center;
        }

        .hint {
            color: #64748b;
            margin: 0 0 22px;
            font-size: 14px;
            text-align: center;
            line-height: 1.6;
        }

        /* Semester status */
        .semester-status {
            padding: 14px 18px;
            border-radius: 10px;
            margin-bottom: 22px;
            font-size: 14px;
            font-weight: 600;
        }

        .status-before {
            background: #eaf8f0;
            color: #166534;
        }

        .status-started {
            background: #fff3e6;
            color: #92400e;
        }

        /* Form */
        .offering-fields {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
        }

        .offering-field label {
            display: block;
            font-weight: 700;
            font-size: 14px;
            margin-bottom: 8px;
            text-align: center;
        }

        .offering-field input,
        .offering-field select {
            width: 100%;
            padding: 12px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            font: inherit;
            background: white;
            color: #142d50;
        }

        .meeting-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 28px 0 12px;
        }

        .meeting-heading h3 {
            margin: 0;
        }

        .meeting-row {
            display: grid;
            grid-template-columns: 1.2fr 1fr 1fr 1fr auto;
            gap: 10px;
            align-items: end;
            margin-bottom: 12px;
            padding: 15px;
            background: #f5f8fd;
            border-radius: 12px;
        }

        .meeting-row .offering-field label {
            font-size: 12px;
        }

        /* Buttons */
        .btn {
            background: #2463b4;
            color: white;
            border: 0;
            border-radius: 9px;
            padding: 11px 18px;
            cursor: pointer;
            font-weight: 700;
        }

        .btn:hover {
            background: #173b70;
        }

        .btn-outline {
            background: white;
            color: #173b70;
            border: 1px solid #aac1df;
        }

        .btn-outline:hover {
            background: #eaf1fc;
        }

        .btn-danger {
            background: white;
            color: #b42318;
            border: 1px solid #eab4ae;
            padding: 11px 13px;
        }

        .btn-danger:hover {
            background: #fff0ef;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 22px;
        }

        /* Messages */
        .notice {
            padding: 14px 18px;
            border-radius: 10px;
            margin-bottom: 22px;
            font-weight: 600;
        }

        .notice-success {
            background: #eaf8f0;
            color: #166534;
        }

        .notice-error {
            background: #fff1f1;
            color: #991b1b;
        }

        /* Sections table */
        .offering-table-wrap {
            overflow-x: auto;
        }

        .offering-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }

        .offering-table th,
        .offering-table td {
            padding: 15px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
        }

        .offering-table th {
            background: #f4f7fc;
            color: #173b70;
            font-size: 13px;
        }

        .meeting-line {
            margin-bottom: 7px;
            font-size: 13px;
            white-space: nowrap;
        }

        .empty {
            color: #64748b;
            text-align: center;
            padding: 22px;
        }

        .protected-label {
            color: #64748b;
            font-size: 13px;
            font-weight: 600;
        }

        /* Cancellation modal */
        .section-delete-overlay[hidden] {
            display: none !important;
        }

        .section-delete-overlay {
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(10, 27, 52, 0.6);
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .section-delete-dialog {
            background: white;
            border-radius: 18px;
            padding: 32px;
            max-width: 440px;
            width: 100%;
            text-align: center;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.2);
        }

        .section-delete-dialog h2 {
            color: #142d50;
        }

        .section-delete-dialog p {
            color: #64748b;
            line-height: 1.7;
        }

        .section-delete-actions {
            display: flex;
            justify-content: center;
            gap: 12px;
            margin-top: 25px;
        }

        /* Responsive */
        @media (max-width: 760px) {
            .offering-fields {
                grid-template-columns: 1fr;
            }

            .meeting-row {
                grid-template-columns: 1fr 1fr;
            }

            .meeting-row .offering-field:first-child {
                grid-column: 1 / -1;
            }

            .meeting-row .btn-danger {
                grid-column: 1 / -1;
            }

            .offering-hero {
                padding: 25px;
            }

            .offering-card {
                padding: 18px;
            }
        }
    </style>
</head>

<body class="doctor-dashboard-page">

    <!-- Unified Doctor Navigation Bar -->
    <header class="navbar doctor-dashboard-navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
            <a href="doctor-courses.php">My Courses</a>
            <a href="manage-assignments.php">Manage Assignments</a>
            
            <a href="manage-grades.php">
                Manage Grades
            </a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
            
        </nav>

    </header>

    <main class="offering-main">

        <!-- Page Header -->
        <section class="offering-hero">

            <h1>Manage Course Offerings</h1>

            <p>
                Create course sections and manually set every
                meeting day, time, and room.
            </p>

        </section>

        <!-- Status Message -->
        <?php if ($notice): ?>

            <div
                class="notice <?= $notice['type'] === 'success'
                    ? 'notice-success'
                    : 'notice-error' ?>"
                role="status"
            >
                <?= h($notice['text']) ?>
            </div>

        <?php endif; ?>

        <!-- Semester Status -->
        <div class="semester-status <?= $beforeSemester
            ? 'status-before'
            : 'status-started' ?>">

            <?php if ($beforeSemester): ?>

                Registration preparation period.
                Sections can be cancelled before
                <?= h(date('d/m/Y', strtotime($semesterStart))) ?>.

            <?php else: ?>

                Section cancellation is closed.
                The semester has started or its start date is not configured.

            <?php endif; ?>

        </div>

        <!-- Create New Section -->
        <section class="offering-card">

            <h2>Create New Section</h2>

            <p class="hint">
                Current semester:
                <?= h($semester . ' ' . $academicYear) ?>.
                Only authorized courses are shown.
            </p>

            <?php if (!$allowedCourses): ?>

                <p class="empty">
                    No courses are assigned to your account yet.
                </p>

            <?php else: ?>

                <form method="post" id="offering-form">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($_SESSION['offerings_csrf']) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="create_section"
                    >

                    <div class="offering-fields">

                        <div class="offering-field">

                            <label for="course_id">Course</label>

                            <select name="course_id" id="course_id" required>

                                <option value="">Choose a course</option>

                                <?php foreach ($allowedCourses as $course): ?>

                                    <option value="<?= (int)$course['id'] ?>">

                                        <?= h(
                                            $course['course_code'] . ' - ' .
                                            $course['course_name'] . ' (' .
                                            $course['credit_hours'] . ' credits)'
                                        ) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="offering-field">

                            <label for="section_number">
                                Section Number
                            </label>

                            <input
                                id="section_number"
                                name="section_number"
                                placeholder="e.g. 3"
                                maxlength="15"
                                pattern="[A-Za-z0-9-]+"
                                required
                            >

                        </div>

                        <div class="offering-field">

                            <label for="capacity">Capacity</label>

                            <input
                                id="capacity"
                                name="capacity"
                                type="number"
                                min="1"
                                max="500"
                                value="40"
                                required
                            >

                        </div>

                    </div>

                    <!-- Weekly Meetings -->
                    <div class="meeting-heading">

                        <h3>Weekly Meetings</h3>

                        <button
                            type="button"
                            class="btn btn-outline"
                            id="add-meeting"
                        >
                            + Add Day / Meeting
                        </button>

                    </div>

                    <p class="hint">
                        Enter each meeting manually.
                        Add as many meeting days as needed.
                    </p>

                    <div id="meeting-rows">

                        <div class="meeting-row">

                            <div class="offering-field">

                                <label>Day</label>

                                <select name="day[]" required>

                                    <option value="">Choose day</option>

                                    <?php foreach ($days as $day): ?>

                                        <option value="<?= h($day) ?>">
                                            <?= h($day) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>

                            <div class="offering-field">

                                <label>Start</label>

                                <input
                                    type="time"
                                    name="start_time[]"
                                    required
                                >

                            </div>

                            <div class="offering-field">

                                <label>End</label>

                                <input
                                    type="time"
                                    name="end_time[]"
                                    required
                                >

                            </div>

                            <div class="offering-field">

                                <label>Room (optional)</label>

                                <input
                                    type="text"
                                    name="room[]"
                                    maxlength="50"
                                    placeholder="e.g. B204"
                                >

                            </div>

                            <button
                                type="button"
                                class="btn btn-danger remove-meeting"
                            >
                                Remove
                            </button>

                        </div>

                    </div>

                    <div class="actions">

                        <button class="btn" type="submit">
                            Create Section
                        </button>

                    </div>

                </form>

            <?php endif; ?>

        </section>

        <!-- Offered Sections -->
        <section class="offering-card">

            <h2>My Offered Sections</h2>

            <p class="hint">
                Before the semester starts, you can cancel sections
                even if students have registered.
                Cancellation history is saved automatically.
            </p>

            <div class="offering-table-wrap">

                <table class="offering-table">

                    <thead>

                        <tr>
                            <th>Course</th>
                            <th>Section</th>
                            <th>Weekly Schedule</th>
                            <th>Capacity</th>
                            <th>Enrolled</th>
                            <th>Actions</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php if (!$offerings): ?>

                            <tr>
                                <td colspan="6" class="empty">
                                    You have no offered sections this semester.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($offerings as $offering): ?>

                                <?php
                                $hasAcademicRecords =
                                    (int)$offering['assignment_count'] > 0 ||
                                    (int)$offering['session_count'] > 0;

                                $canCancel =
                                    $beforeSemester &&
                                    !$hasAcademicRecords;
                                ?>

                                <tr>

                                    <td>

                                        <strong>
                                            <?= h($offering['course_code']) ?>
                                        </strong>

                                        <div>
                                            <?= h($offering['course_name']) ?>
                                        </div>

                                    </td>

                                    <td>
                                        <?= h($offering['section_number']) ?>
                                    </td>

                                    <td>

                                        <?php foreach (
                                            $bySection[(int)$offering['id']] ?? []
                                            as $meeting
                                        ): ?>

                                            <div class="meeting-line">

                                                <?= h($meeting['day_of_week']) ?>:

                                                <?= h(displayTime($meeting['start_time'])) ?>

                                                -

                                                <?= h(displayTime($meeting['end_time'])) ?>

                                                <?php if ($meeting['room']): ?>

                                                    |
                                                    <?= h($meeting['room']) ?>

                                                <?php endif; ?>

                                            </div>

                                        <?php endforeach; ?>

                                    </td>

                                    <td>
                                        <?= (int)$offering['capacity'] ?>
                                    </td>

                                    <td>
                                        <?= (int)$offering['enrolled_count'] ?>
                                    </td>

                                    <td>

                                        <?php if ($canCancel): ?>

                                            <form
                                                method="post"
                                                onsubmit="return confirmCancelSection(event, this);"
                                                data-course="<?= h($offering['course_code']) ?>"
                                                data-section="<?= h($offering['section_number']) ?>"
                                                data-students="<?= (int)$offering['enrolled_count'] ?>"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= h($_SESSION['offerings_csrf']) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="cancel_section"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="section_id"
                                                    value="<?= (int)$offering['id'] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn btn-danger"
                                                >
                                                    Cancel Section
                                                </button>

                                            </form>

                                        <?php else: ?>

                                            <span class="protected-label">
                                                🔒 Protected
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

    <!-- Cancellation Confirmation Modal -->
    <div
        id="cancel-section-modal"
        class="section-delete-overlay"
        hidden
    >

        <div
            class="section-delete-dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="cancel-section-title"
        >

            <div style="font-size:38px;">
                ⚠️
            </div>

            <h2 id="cancel-section-title">
                Cancel Section?
            </h2>

            <p id="cancel-section-details"></p>

            <p>
                This will remove the section and its meetings.
                Registered students will be unenrolled.
                A cancellation record will be saved.
            </p>

            <div class="section-delete-actions">

                <button
                    type="button"
                    class="btn btn-outline"
                    id="cancel-action"
                >
                    Go Back
                </button>

                <button
                    type="button"
                    class="btn btn-danger"
                    id="confirm-cancellation"
                >
                    Yes, Cancel Section
                </button>

            </div>

        </div>

    </div>

    <script>
        // Weekly meeting rows
        const rows = document.getElementById('meeting-rows');
        const addButton = document.getElementById('add-meeting');

        if (rows && addButton) {

            addButton.addEventListener('click', function() {

                if (rows.children.length >= 14) {
                    alert('Maximum 14 meetings per section.');
                    return;
                }

                const clone = rows.firstElementChild.cloneNode(true);

                clone.querySelectorAll('input, select').forEach(function(field) {
                    field.value = '';
                });

                rows.appendChild(clone);
            });

            rows.addEventListener('click', function(event) {

                if (!event.target.classList.contains('remove-meeting')) {
                    return;
                }

                if (rows.children.length === 1) {
                    alert('At least one meeting is required.');
                    return;
                }

                event.target.closest('.meeting-row').remove();
            });
        }

        // Section cancellation modal
        let pendingCancellation = null;

        const modal = document.getElementById('cancel-section-modal');
        const details = document.getElementById('cancel-section-details');
        const backButton = document.getElementById('cancel-action');
        const confirmButton = document.getElementById('confirm-cancellation');

        function confirmCancelSection(event, form) {

            event.preventDefault();

            pendingCancellation = form;

            const course = form.dataset.course;
            const section = form.dataset.section;
            const students = form.dataset.students;

            details.textContent =
                'Course: ' + course +
                ' | Section: ' + section +
                ' | Affected students: ' + students;

            modal.hidden = false;
            backButton.focus();

            return false;
        }

        function closeCancellation() {

            modal.hidden = true;
            pendingCancellation = null;

            confirmButton.disabled = false;
            confirmButton.textContent = 'Yes, Cancel Section';
        }

        backButton.addEventListener('click', closeCancellation);

        confirmButton.addEventListener('click', function() {

            if (pendingCancellation) {

                confirmButton.disabled = true;
                confirmButton.textContent = 'Cancelling...';

                pendingCancellation.submit();
            }
        });

        modal.addEventListener('click', function(event) {

            if (event.target === modal) {
                closeCancellation();
            }
        });

        document.addEventListener('keydown', function(event) {

            if (event.key === 'Escape' && !modal.hidden) {
                closeCancellation();
            }
        });
    </script>

</body>
</html>


