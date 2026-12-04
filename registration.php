<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatTime($time) {
    if (!$time) {
        return '-';
    }

    return date('g:i A', strtotime($time));
}

function shortDay($day) {
    $days = [
        'Sunday' => 'Sun',
        'Monday' => 'Mon',
        'Tuesday' => 'Tue',
        'Wednesday' => 'Wed',
        'Thursday' => 'Thu',
        'Friday' => 'Fri',
        'Saturday' => 'Sat'
    ];

    return $days[$day] ?? $day;
}

$studentId = (int)$_SESSION['user_id'];
require_once __DIR__ . '/config/academic-semester.php';
$activeTerm = activeAcademicSemester($pdo);
$semester = $activeTerm['semester'] ?? '';
$academicYear = $activeTerm['academic_year'] ?? '';
$semesterLabel = $activeTerm ? $semester . ' ' . $academicYear : 'No active semester';

$message = $_SESSION['registration_message'] ?? '';
unset($_SESSION['registration_message']);

if (empty($_SESSION['registration_csrf'])) {
    $_SESSION['registration_csrf'] = bin2hex(random_bytes(32));
}

// Student information
$stmt = $pdo->prepare("
    SELECT
        u.full_name,
        u.student_number,
        u.major_id,
        m.major_name
    FROM users u
    LEFT JOIN majors m ON m.id = u.major_id
    WHERE u.id = ?
      AND u.role = 'student'
");

$stmt->execute([$studentId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    http_response_code(403);
    exit('Student account not found.');
}

// Register or drop a course
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['registration_csrf'], $token)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $action = (string)($_POST['action'] ?? '');

    $sectionId = filter_var(
        $_POST['section_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$sectionId || !in_array($action, ['register', 'drop'], true)) {

        $_SESSION['registration_message'] = 'Invalid registration request.';

    } else {

        try {
            $pdo->beginTransaction();
            $lockedTerm = activeAcademicSemester($pdo, true);
            if (!$lockedTerm || $lockedTerm['id'] !== ($activeTerm['id'] ?? null) || !$lockedTerm['can_register']) {
                $pdo->rollBack();
                $_SESSION['registration_message'] = 'Course registration is closed.';
                header('Location: registration.php', true, 303);
                exit;
            }

            // Lock student to prevent simultaneous registration requests
            $lock = $pdo->prepare("
                SELECT id, major_id
                FROM users
                WHERE id = ?
                  AND role = 'student'
                FOR UPDATE
            ");

            $lock->execute([$studentId]);
            $lockedStudent = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$lockedStudent) {
                throw new RuntimeException('Student account not found.');
            }

            if ($action === 'register') {

                // Check that the section belongs to the current semester
                $stmt = $pdo->prepare("
                    SELECT id, course_id, capacity
                    FROM course_sections
                    WHERE id = ?
                      AND semester = ?
                      AND academic_year = ?
                ");

                $stmt->execute([
                    $sectionId,
                    $semester,
                    $academicYear
                ]);

                $section = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$section) {

                    $result = 'This section is not available for the current semester.';

                } elseif (empty($lockedStudent['major_id'])) {

                    $result = 'Your major has not been assigned yet.';

                } else {

                    $courseId = (int)$section['course_id'];
                    $majorId = (int)$lockedStudent['major_id'];

                    // Check if course belongs to student's major
                    $planCheck = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM major_courses
                        WHERE major_id = ?
                          AND course_id = ?
                    ");

                    $planCheck->execute([
                        $majorId,
                        $courseId
                    ]);

                    $inStudyPlan = (int)$planCheck->fetchColumn() > 0;

                    // Check if student passed the course previously
                    $passedCheck = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM enrollments e
                        INNER JOIN grades g
                            ON g.enrollment_id = e.id
                        WHERE e.student_id = ?
                          AND e.course_id = ?
                          AND g.final_mark >= 60
                    ");

                    $passedCheck->execute([
                        $studentId,
                        $courseId
                    ]);

                    $alreadyPassed = (int)$passedCheck->fetchColumn() > 0;

                    if (!$inStudyPlan) {

                        $result = 'This course is not part of your study plan.';

                    } elseif ($alreadyPassed) {

                        $result = 'You have already passed this course.';

                    } else {

                        // Prevent duplicate registration in the CURRENT semester
                        // Previous failed attempts in older semesters are allowed
                        $check = $pdo->prepare("
                            SELECT e.id
                            FROM enrollments e
                            INNER JOIN course_sections cs
                                ON cs.id = e.section_id
                            WHERE e.student_id = ?
                              AND e.course_id = ?
                              AND cs.semester = ?
                              AND cs.academic_year = ?
                            LIMIT 1
                        ");

                        $check->execute([
                            $studentId,
                            $courseId,
                            $semester,
                            $academicYear
                        ]);

                        if ($check->fetch()) {

                            $result = 'You are already registered in this course for the current semester.';

                        } else {

                            // Section must have scheduled meetings
                            $meetingCheck = $pdo->prepare("
                                SELECT COUNT(*)
                                FROM section_meetings
                                WHERE section_id = ?
                            ");

                            $meetingCheck->execute([$sectionId]);

                            if ((int)$meetingCheck->fetchColumn() === 0) {

                                $result = 'This section has no scheduled meetings yet.';

                            } else {

                                // Check schedule conflicts
                                $conflictStmt = $pdo->prepare("
                                    SELECT
                                        c.course_code,
                                        sm_old.day_of_week,
                                        sm_old.start_time,
                                        sm_old.end_time
                                    FROM section_meetings sm_new

                                    INNER JOIN section_meetings sm_old
                                        ON sm_new.day_of_week = sm_old.day_of_week
                                       AND sm_new.start_time < sm_old.end_time
                                       AND sm_new.end_time > sm_old.start_time

                                    INNER JOIN enrollments e
                                        ON e.section_id = sm_old.section_id

                                    INNER JOIN course_sections cs_old
                                        ON cs_old.id = e.section_id

                                    INNER JOIN courses c
                                        ON c.id = cs_old.course_id

                                    WHERE sm_new.section_id = ?
                                      AND e.student_id = ?
                                      AND cs_old.semester = ?
                                      AND cs_old.academic_year = ?
                                    LIMIT 1
                                ");

                                $conflictStmt->execute([
                                    $sectionId,
                                    $studentId,
                                    $semester,
                                    $academicYear
                                ]);

                                $conflict = $conflictStmt->fetch(PDO::FETCH_ASSOC);

                                if ($conflict) {

                                    $result = 'Schedule conflict with ' .
                                        $conflict['course_code'] . ' on ' .
                                        $conflict['day_of_week'] . ' (' .
                                        formatTime($conflict['start_time']) . ' - ' .
                                        formatTime($conflict['end_time']) . ').';

                                } else {

                                    // Lock section and check seats
                                    $sectionLock = $pdo->prepare("
                                        SELECT id, capacity
                                        FROM course_sections
                                        WHERE id = ?
                                        FOR UPDATE
                                    ");

                                    $sectionLock->execute([$sectionId]);
                                    $locked = $sectionLock->fetch(PDO::FETCH_ASSOC);

                                    $countStmt = $pdo->prepare("
                                        SELECT COUNT(*)
                                        FROM enrollments
                                        WHERE section_id = ?
                                    ");

                                    $countStmt->execute([$sectionId]);
                                    $enrolled = (int)$countStmt->fetchColumn();

                                    if (
                                        !$locked ||
                                        $enrolled >= (int)$locked['capacity']
                                    ) {

                                        $result = 'This section is full.';

                                    } else {

                                        // Insert a NEW enrollment
                                        // Old failed attempts and grades remain unchanged
                                        $insert = $pdo->prepare("
                                            INSERT INTO enrollments
                                                (student_id, course_id, section_id)
                                            VALUES (?, ?, ?)
                                        ");

                                        $insert->execute([
                                            $studentId,
                                            $courseId,
                                            $sectionId
                                        ]);

                                        $result = 'Course registered successfully.';
                                    }
                                }
                            }
                        }
                    }
                }

            } else {

                // Prevent dropping courses with finalized grades
                $gradeCheck = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM enrollments e
                    INNER JOIN grades g
                        ON g.enrollment_id = e.id
                    INNER JOIN course_sections cs
                        ON cs.id = e.section_id
                    WHERE e.student_id = ?
                      AND e.section_id = ?
                      AND cs.semester = ?
                      AND cs.academic_year = ?
                      AND g.final_mark IS NOT NULL
                ");

                $gradeCheck->execute([
                    $studentId,
                    $sectionId,
                    $semester,
                    $academicYear
                ]);

                if ((int)$gradeCheck->fetchColumn() > 0) {

                    $result = 'You cannot drop a course with a finalized grade.';

                } else {

                    $stmt = $pdo->prepare("
                        DELETE e
                        FROM enrollments e
                        INNER JOIN course_sections cs
                            ON cs.id = e.section_id
                        WHERE e.student_id = ?
                          AND e.section_id = ?
                          AND cs.semester = ?
                          AND cs.academic_year = ?
                    ");

                    $stmt->execute([
                        $studentId,
                        $sectionId,
                        $semester,
                        $academicYear
                    ]);

                    $result = $stmt->rowCount()
                        ? 'Course dropped successfully.'
                        : 'Registration not found.';
                }
            }

            $pdo->commit();
            $_SESSION['registration_message'] = $result;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Registration error: ' . $e->getMessage());

            $_SESSION['registration_message'] =
                'Could not complete the request. Please try again.';
        }
    }

    header('Location: registration.php', true, 303);
    exit;
}

// Available sections for student's major
$sections = [];

if (!empty($student['major_id'])) {

    $stmt = $pdo->prepare("
        SELECT
            cs.id AS section_id,
            cs.section_number,
            cs.capacity,
            c.id AS course_id,
            c.course_code,
            c.course_name,
            c.credit_hours,
            u.full_name AS doctor_name,
            (
                SELECT COUNT(*)
                FROM enrollments e
                WHERE e.section_id = cs.id
            ) AS enrolled_count

        FROM course_sections cs
        INNER JOIN courses c
            ON c.id = cs.course_id
        INNER JOIN major_courses mc
            ON mc.course_id = c.id
        LEFT JOIN users u
            ON u.id = cs.doctor_id

        WHERE cs.semester = ?
          AND cs.academic_year = ?
          AND mc.major_id = ?

          AND NOT EXISTS (
              SELECT 1
              FROM enrollments e2
              INNER JOIN grades g
                  ON g.enrollment_id = e2.id
              WHERE e2.student_id = ?
                AND e2.course_id = c.id
                AND g.final_mark >= 60
          )

        ORDER BY c.course_code, cs.section_number
    ");

    $stmt->execute([
        $semester,
        $academicYear,
        $student['major_id'],
        $studentId
    ]);

    $sections = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Get section meetings
$meetingsBySection = [];

if ($sections) {

    $sectionIds = array_column($sections, 'section_id');

    $placeholders = implode(
        ',',
        array_fill(0, count($sectionIds), '?')
    );

    $meetingStmt = $pdo->prepare("
        SELECT
            section_id,
            day_of_week,
            start_time,
            end_time,
            room
        FROM section_meetings
        WHERE section_id IN ($placeholders)
        ORDER BY
            FIELD(
                day_of_week,
                'Sunday',
                'Monday',
                'Tuesday',
                'Wednesday',
                'Thursday',
                'Friday',
                'Saturday'
            ),
            start_time
    ");

    $meetingStmt->execute($sectionIds);

    foreach ($meetingStmt->fetchAll(PDO::FETCH_ASSOC) as $meeting) {
        $meetingsBySection[(int)$meeting['section_id']][] = $meeting;
    }
}

// Student's registered courses for current semester
$stmt = $pdo->prepare("
    SELECT
        e.section_id,
        c.course_code,
        c.course_name,
        c.credit_hours,
        cs.section_number,

        EXISTS (
            SELECT 1
            FROM grades g
            WHERE g.enrollment_id = e.id
              AND g.final_mark IS NOT NULL
        ) AS has_final_grade

    FROM enrollments e
    INNER JOIN courses c
        ON c.id = e.course_id
    INNER JOIN course_sections cs
        ON cs.id = e.section_id

    WHERE e.student_id = ?
      AND cs.semester = ?
      AND cs.academic_year = ?

    ORDER BY c.course_code
");

$stmt->execute([
    $studentId,
    $semester,
    $academicYear
]);

$registered = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Registered course codes
$registeredCodes = array_column(
    $registered,
    'course_code'
);

// Registered section IDs
$registeredSectionIds = array_map(
    'intval',
    array_column($registered, 'section_id')
);

// Registered hours
$registeredHours = array_sum(
    array_map(
        'intval',
        array_column($registered, 'credit_hours')
    )
);

// Count available sections
$availableCount = 0;

foreach ($sections as $section) {

    $isRegistered = in_array(
        (int)$section['section_id'],
        $registeredSectionIds,
        true
    );

    $isRegisteredInAnotherSection =
        !$isRegistered &&
        in_array(
            $section['course_code'],
            $registeredCodes,
            true
        );

    $hasSeats =
        (int)$section['enrolled_count'] < (int)$section['capacity'];

    $hasMeetings = !empty(
        $meetingsBySection[(int)$section['section_id']]
    );

    if (
        !$isRegistered &&
        !$isRegisteredInAnotherSection &&
        $hasSeats &&
        $hasMeetings
    ) {
        $availableCount++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Course Registration - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .section-schedule-list {
            display: flex;
            flex-direction: column;
            gap: 7px;
            min-width: 150px;
        }

        .section-meeting {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 7px;
            font-size: 13px;
            white-space: nowrap;
        }

        .section-day {
            display: inline-block;
            min-width: 38px;
            padding: 4px 7px;
            border-radius: 6px;
            background: #eaf1fc;
            color: #173b70;
            font-weight: 700;
            text-align: center;
        }

        .section-time {
            color: #334155;
            font-weight: 500;
        }

        .section-room {
            font-size: 12px;
            color: #64748b;
        }

        .section-doctor {
            color: #334155;
            font-weight: 500;
        }

        .section-not-set {
            color: #b45309;
            font-size: 13px;
            font-weight: 600;
        }

        .student-registration-table {
            min-width: 1080px;
        }

        .student-registration-table td {
            vertical-align: middle;
        }

        .other-section-btn {
            background: #fff3d6;
            color: #9a6700;
            border: none;
            cursor: not-allowed;
        }
    </style>
</head>

<body class="registration-page">

    <header class="navbar" id="main-navbar"></header>

    <main class="student-registration-main">

        <!-- Hero -->
        <section class="student-registration-hero">

            <div class="student-registration-hero-content">

                <span class="student-registration-label">
                    STUDENT PORTAL
                </span>

                <h1>Course Registration</h1>

                <p>
                    Explore available courses, compare section schedules,
                    and plan your semester.
                </p>

            </div>

            <div class="student-registration-hero-icon">
                📚
            </div>

        </section>

        <!-- Student Information -->
        <section class="student-registration-content">

            <div class="student-registration-heading">
                <h2>Student Information</h2>
                <p>Your academic registration details.</p>
            </div>

            <div class="student-registration-info-card">

                <div class="student-registration-info-grid">

                    <div class="student-registration-info-item">

                        <span>Student Name</span>
                        <strong><?= h($student['full_name']) ?></strong>

                    </div>

                    <div class="student-registration-info-item">

                        <span>Student ID</span>
                        <strong><?= h($student['student_number']) ?></strong>

                    </div>

                    <div class="student-registration-info-item">

                        <span>Major</span>
                        <strong><?= h($student['major_name'] ?? 'Not Assigned') ?></strong>

                    </div>

                    <div class="student-registration-info-item">

                        <span>Semester</span>
                        <strong><?= h($semesterLabel) ?></strong>

                    </div>

                </div>
            </div>

        </section>

        <!-- Registration Overview -->
        <section class="student-registration-content">

            <div class="student-registration-heading">
                <h2>Registration Overview</h2>
                <p>Your current registration summary.</p>
            </div>

            <div class="student-registration-summary">

                <div class="student-registration-summary-card">

                    <span>Registered Courses</span>
                    <strong id="registered-count">
                        <?= count($registered) ?>
                    </strong>

                </div>

                <div class="student-registration-summary-card">

                    <span>Registered Credit Hours</span>
                    <strong id="registered-hours">
                        <?= (int)$registeredHours ?>
                    </strong>

                </div>

                <div class="student-registration-summary-card">

                    <span>Available Sections</span>
                    <strong><?= (int)$availableCount ?></strong>

                </div>

            </div>

        </section>

        <!-- Available Sections -->
        <section class="student-registration-content">

            <div class="student-registration-heading-row">

                <div class="student-registration-heading">

                    <h2>Available Courses</h2>

                    <p>
                        Compare sections, meeting times, instructors,
                        and available seats before registering.
                    </p>

                </div>

                <span class="student-registration-count">
                    <?= count($sections) ?> Sections
                </span>

            </div>

            <div class="student-registration-table-card">

                <div class="student-registration-table-wrapper">

                    <table class="student-registration-table">

                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th>Credits</th>
                                <th>Section</th>
                                <th>Instructor</th>
                                <th>Days &amp; Times</th>
                                <th>Room</th>
                                <th>Seats</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (!$sections): ?>

                            <tr>
                                <td colspan="9" class="student-registration-empty">
                                    <?= empty($student['major_id'])
                                        ? 'Your major has not been assigned yet.'
                                        : 'No sections available for your major this semester.'
                                    ?>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($sections as $section): ?>

                                <?php
                                $sectionId = (int)$section['section_id'];

                                $isRegistered = in_array(
                                    $sectionId,
                                    $registeredSectionIds,
                                    true
                                );

                                $isRegisteredInAnotherSection =
                                    !$isRegistered &&
                                    in_array(
                                        $section['course_code'],
                                        $registeredCodes,
                                        true
                                    );

                                $seats = max(
                                    0,
                                    (int)$section['capacity'] -
                                    (int)$section['enrolled_count']
                                );

                                $meetings =
                                    $meetingsBySection[$sectionId] ?? [];

                                $rooms = [];

                                foreach ($meetings as $meeting) {
                                    if (!empty($meeting['room'])) {
                                        $rooms[] = $meeting['room'];
                                    }
                                }

                                $rooms = array_unique($rooms);
                                ?>

                                <tr>

                                    <td>
                                        <span class="student-registration-code">
                                            <?= h($section['course_code']) ?>
                                        </span>
                                    </td>

                                    <td class="student-registration-course-name">
                                        <?= h($section['course_name']) ?>
                                    </td>

                                    <td>
                                        <?= (int)$section['credit_hours'] ?>
                                    </td>

                                    <td>
                                        <?= h($section['section_number']) ?>
                                    </td>

                                    <td>
                                        <span class="section-doctor">
                                            <?= h($section['doctor_name'] ?: 'Not assigned') ?>
                                        </span>
                                    </td>

                                    <td>

                                        <?php if (!$meetings): ?>

                                            <span class="section-not-set">
                                                Schedule not set
                                            </span>

                                        <?php else: ?>

                                            <div class="section-schedule-list">

                                                <?php foreach ($meetings as $meeting): ?>

                                                    <div class="section-meeting">

                                                        <span class="section-day">
                                                            <?= h(shortDay($meeting['day_of_week'])) ?>
                                                        </span>

                                                        <span class="section-time">
                                                            <?= h(formatTime($meeting['start_time'])) ?>
                                                            -
                                                            <?= h(formatTime($meeting['end_time'])) ?>
                                                        </span>

                                                    </div>

                                                <?php endforeach; ?>

                                            </div>

                                        <?php endif; ?>

                                    </td>

                                    <td>
                                        <span class="section-room">
                                            <?= $rooms
                                                ? h(implode(', ', $rooms))
                                                : 'Not assigned'
                                            ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="student-registration-seats">
                                            <?= $seats ?> Seats
                                        </span>
                                    </td>

                                    <td>

                                        <?php if ($isRegistered): ?>

                                            <button
                                                class="student-register-btn is-registered"
                                                disabled
                                            >
                                                Registered
                                            </button>

                                        <?php elseif ($isRegisteredInAnotherSection): ?>

                                            <button
                                                class="student-register-btn other-section-btn"
                                                disabled
                                                title="You are already registered in another section"
                                            >
                                                Other Section
                                            </button>

                                        <?php elseif ($seats === 0): ?>

                                            <button
                                                class="student-register-btn"
                                                disabled
                                            >
                                                Full
                                            </button>

                                        <?php elseif (!$meetings): ?>

                                            <button
                                                class="student-register-btn"
                                                disabled
                                                title="Section schedule is not set"
                                            >
                                                Unavailable
                                            </button>

                                        <?php else: ?>

                                            <form method="post">

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= h($_SESSION['registration_csrf']) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="register"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="section_id"
                                                    value="<?= $sectionId ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="student-register-btn"
                                                >
                                                    Register
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <p
                id="registration-message"
                class="student-registration-message"
                role="status"
                aria-live="polite"
            ><?= h($message) ?></p>

        </section>

        <!-- Registered Courses -->
        <section class="student-registration-content">

            <div class="student-registration-heading">

                <h2>My Registered Courses</h2>
                <p>Courses you have selected for this semester.</p>

            </div>

            <div class="student-registration-table-card">

                <div class="student-registration-table-wrapper">

                    <table class="student-registration-table">

                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th>Section</th>
                                <th>Credit Hours</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody id="registered-courses-list">

                        <?php if (!$registered): ?>

                            <tr>
                                <td colspan="5" class="student-registration-empty">
                                    No courses registered yet.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($registered as $course): ?>

                                <tr>

                                    <td>
                                        <span class="student-registration-code">
                                            <?= h($course['course_code']) ?>
                                        </span>
                                    </td>

                                    <td class="student-registration-course-name">
                                        <?= h($course['course_name']) ?>
                                    </td>

                                    <td>
                                        <?= h($course['section_number']) ?>
                                    </td>

                                    <td>
                                        <?= (int)$course['credit_hours'] ?>
                                    </td>

                                    <td>

                                        <?php if ((int)$course['has_final_grade'] === 1): ?>

                                            <button
                                                class="student-drop-btn"
                                                disabled
                                                title="Final grade already recorded"
                                            >
                                                Locked
                                            </button>

                                        <?php else: ?>

                                            <form
                                                method="post"
                                                onsubmit="return showDropConfirmation(event, this);"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= h($_SESSION['registration_csrf']) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="drop"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="section_id"
                                                    value="<?= (int)$course['section_id'] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="student-drop-btn"
                                                >
                                                    Drop
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

        </section>

    </main>

    <!-- Drop Confirmation Modal -->
    <div id="drop-modal" class="drop-modal-overlay" hidden>

        <div
            class="drop-modal-box"
            role="dialog"
            aria-modal="true"
            aria-labelledby="drop-modal-title"
        >

            <div class="drop-modal-icon">📚</div>

            <h2 id="drop-modal-title">Drop Course?</h2>

            <p>
                Are you sure you want to drop this course?
                You can register again if seats are available.
            </p>

            <div class="drop-modal-actions">

                <button
                    type="button"
                    id="cancel-drop"
                    class="drop-modal-cancel"
                >
                    Cancel
                </button>

                <button
                    type="button"
                    id="confirm-drop"
                    class="drop-modal-confirm"
                >
                    Yes, Drop Course
                </button>

            </div>
        </div>
    </div>

    <script>
        let pendingDropForm = null;

        const dropModal = document.getElementById("drop-modal");
        const cancelDropButton = document.getElementById("cancel-drop");
        const confirmDropButton = document.getElementById("confirm-drop");

        function showDropConfirmation(event, form) {
            event.preventDefault();

            pendingDropForm = form;
            dropModal.hidden = false;
            cancelDropButton.focus();

            return false;
        }

        function closeDropConfirmation() {
            dropModal.hidden = true;
            pendingDropForm = null;

            confirmDropButton.disabled = false;
            confirmDropButton.textContent = "Yes, Drop Course";
        }

        cancelDropButton.addEventListener(
            "click",
            closeDropConfirmation
        );

        confirmDropButton.addEventListener("click", function() {
            if (pendingDropForm) {
                confirmDropButton.disabled = true;
                confirmDropButton.textContent = "Dropping...";
                pendingDropForm.submit();
            }
        });

        dropModal.addEventListener("click", function(event) {
            if (event.target === dropModal) {
                closeDropConfirmation();
            }
        });

        document.addEventListener("keydown", function(event) {
            if (event.key === "Escape" && !dropModal.hidden) {
                closeDropConfirmation();
            }
        });
    </script>

    <script src="js/navbar.js"></script>

</body>
</html>