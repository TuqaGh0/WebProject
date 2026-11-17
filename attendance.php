
<?php
require_once __DIR__ . '/config/doctor-auth.php';
require_once __DIR__ . '/config/db.php';

$doctorId = (int)$_SESSION['user_id'];

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['attendance_csrf'];

$sectionsStmt = $pdo->prepare("
    SELECT
        cs.id,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        c.course_code,
        c.course_name
    FROM course_sections cs
    INNER JOIN courses c ON c.id = cs.course_id
    WHERE cs.doctor_id = ?
    ORDER BY c.course_name, cs.section_number
");
$sectionsStmt->execute([$doctorId]);
$sections = $sectionsStmt->fetchAll(PDO::FETCH_ASSOC);

$sectionId = filter_var(
    $_POST['section_id'] ?? $_GET['section_id'] ?? null,
    FILTER_VALIDATE_INT
);

$selectedDate = (string)(
    $_POST['session_date'] ??
    $_GET['session_date'] ??
    date('Y-m-d')
);

$selectedTime = (string)(
    $_POST['start_time'] ??
    $_GET['start_time'] ??
    '09:00'
);

$validDate = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $selectedDate
);

$dateIsValid = $validDate &&
    $validDate->format('Y-m-d') === $selectedDate;

$timeIsValid = (bool)preg_match(
    '/^([01][0-9]|2[0-3]):[0-5][0-9]$/',
    $selectedTime
);

$selectedSection = null;

foreach ($sections as $section) {
    if ((int)$section['id'] === (int)$sectionId) {
        $selectedSection = $section;
        break;
    }
}

$notice = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $csrfToken,
            (string)($_POST['csrf_token'] ?? '')
        )) {
            throw new RuntimeException('Invalid request token.');
        }

        if (!$selectedSection) {
            throw new RuntimeException('Please select your section.');
        }

        if (!$dateIsValid || !$timeIsValid) {
            throw new RuntimeException(
                'Please select a valid lecture date and time.'
            );
        }

        $submittedStatuses = $_POST['status'] ?? [];

        if (!is_array($submittedStatuses)) {
            throw new RuntimeException('Invalid attendance data.');
        }

        $pdo->beginTransaction();

        // Lock the section to serialize attendance saving.
        $lockStmt = $pdo->prepare("
            SELECT id
            FROM course_sections
            WHERE id = ? AND doctor_id = ?
            FOR UPDATE
        ");
        $lockStmt->execute([$sectionId, $doctorId]);

        if (!$lockStmt->fetchColumn()) {
            throw new RuntimeException('Section access denied.');
        }

        $enrolledStmt = $pdo->prepare("
            SELECT student_id
            FROM enrollments
            WHERE section_id = ?
        ");
        $enrolledStmt->execute([$sectionId]);

        $studentIds = array_map(
            'intval',
            $enrolledStmt->fetchAll(PDO::FETCH_COLUMN)
        );

        if (!$studentIds) {
            throw new RuntimeException(
                'No students enrolled in this section.'
            );
        }

        if (count($submittedStatuses) !== count($studentIds)) {
            throw new RuntimeException(
                'Please mark attendance for all students.'
            );
        }

        foreach ($studentIds as $studentId) {
            $status = $submittedStatuses[$studentId] ?? null;

            if (!in_array($status, ['present', 'absent'], true)) {
                throw new RuntimeException(
                    'Please mark attendance for all students.'
                );
            }
        }

        foreach (array_keys($submittedStatuses) as $postedId) {
            if (
                !ctype_digit((string)$postedId) ||
                !in_array((int)$postedId, $studentIds, true)
            ) {
                throw new RuntimeException('Invalid student in request.');
            }
        }

        // Find existing lecture session.
        $sessionStmt = $pdo->prepare("
            SELECT id
            FROM class_sessions
            WHERE section_id = ?
              AND session_date = ?
              AND start_time = ?
            ORDER BY id ASC
            LIMIT 1
        ");

        $sessionStmt->execute([
            $sectionId,
            $selectedDate,
            $selectedTime . ':00'
        ]);

        $sessionId = $sessionStmt->fetchColumn();

        if (!$sessionId) {
            $createSession = $pdo->prepare("
                INSERT INTO class_sessions
                    (section_id, session_date, start_time)
                VALUES (?, ?, ?)
            ");

            $createSession->execute([
                $sectionId,
                $selectedDate,
                $selectedTime . ':00'
            ]);

            $sessionId = $pdo->lastInsertId();
        }

        $findAttendance = $pdo->prepare("
            SELECT id
            FROM attendance
            WHERE session_id = ?
              AND student_id = ?
            ORDER BY id ASC
            LIMIT 1
        ");

        $insertAttendance = $pdo->prepare("
            INSERT INTO attendance
                (session_id, student_id, status)
            VALUES (?, ?, ?)
        ");

        $updateAttendance = $pdo->prepare("
            UPDATE attendance
            SET status = ?
            WHERE id = ?
        ");

        foreach ($studentIds as $studentId) {
            $status = $submittedStatuses[$studentId];

            $findAttendance->execute([
                $sessionId,
                $studentId
            ]);

            $attendanceId = $findAttendance->fetchColumn();

            if ($attendanceId) {
                $updateAttendance->execute([
                    $status,
                    $attendanceId
                ]);
            } else {
                $insertAttendance->execute([
                    $sessionId,
                    $studentId,
                    $status
                ]);
            }
        }

        $pdo->commit();

        $_SESSION['attendance_notice'] = [
            'type' => 'success',
            'text' => 'Attendance saved successfully!'
        ];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['attendance_notice'] = [
            'type' => 'error',
            'text' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Could not save attendance.'
        ];

        if (!($e instanceof RuntimeException)) {
            error_log('Attendance error: ' . $e->getMessage());
        }
    }

    $params = http_build_query([
        'section_id' => $sectionId,
        'session_date' => $selectedDate,
        'start_time' => $selectedTime
    ]);

    header('Location: attendance.php?' . $params, true, 303);
    exit;
}

$notice = $_SESSION['attendance_notice'] ?? null;
unset($_SESSION['attendance_notice']);

$students = [];
$existingSessionId = null;

if ($selectedSection && $dateIsValid && $timeIsValid) {
    $studentsStmt = $pdo->prepare("
        SELECT
            u.id,
            u.student_number,
            u.full_name
        FROM enrollments e
        INNER JOIN users u ON u.id = e.student_id
        WHERE e.section_id = ?
          AND u.role = 'student'
        ORDER BY u.full_name
    ");

    $studentsStmt->execute([$sectionId]);
    $students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

    $sessionStmt = $pdo->prepare("
        SELECT id
        FROM class_sessions
        WHERE section_id = ?
          AND session_date = ?
          AND start_time = ?
        ORDER BY id ASC
        LIMIT 1
    ");

    $sessionStmt->execute([
        $sectionId,
        $selectedDate,
        $selectedTime . ':00'
    ]);

    $existingSessionId = $sessionStmt->fetchColumn();
}

$attendanceRecords = [];

if ($existingSessionId) {
    $recordsStmt = $pdo->prepare("
        SELECT student_id, status
        FROM attendance
        WHERE session_id = ?
    ");

    $recordsStmt->execute([$existingSessionId]);

    foreach ($recordsStmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
        $attendanceRecords[(int)$record['student_id']] =
            $record['status'];
    }
}

$presentCount = count(
    array_filter(
        $attendanceRecords,
        fn($status) => $status === 'present'
    )
);

$absentCount = count(
    array_filter(
        $attendanceRecords,
        fn($status) => $status === 'absent'
    )
);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Attendance Management - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .attendance-notice {
            margin: 18px 0;
            padding: 14px 18px;
            border-radius: 10px;
            font-weight: 600;
        }

        .attendance-notice.success {
            background: #e8f7ee;
            color: #176438;
        }

        .attendance-notice.error {
            background: #fff0f0;
            color: #a12323;
        }

        .attendance-filters {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            align-items: end;
        }

        .attendance-field {
            flex: 1;
            min-width: 180px;
        }

        .attendance-field label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .attendance-field select,
        .attendance-field input {
            width: 100%;
            padding: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font: inherit;
        }

        .attendance-load-btn {
            background: #2463b4;
            color: white;
            border: none;
            padding: 12px 22px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
        }

        .attendance-load-btn:hover {
            background: #173b70;
        }

        .attendance-table-wrapper {
            overflow-x: auto;
        }

        .attendance-radio {
            width: 19px;
            height: 19px;
            cursor: pointer;
            accent-color: #2463b4;
        }

        .attendance-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin: 18px 0;
        }

        .attendance-summary span {
            background: #edf3fb;
            color: #173b70;
            padding: 10px 14px;
            border-radius: 8px;
            font-weight: 600;
        }

        .attendance-session-note {
            color: #64748b;
            font-size: 13px;
            margin-top: 10px;
        }

        .attendance-table-footer {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: center;
            padding: 18px;
        }

        .save-attendance-btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        .attendance-empty {
            text-align: center;
            padding: 28px;
            color: #64748b;
        }
    </style>
</head>

<body class="attendance-page">

    <!-- Doctor Navbar -->
    <header class="navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
            <a href="doctor-courses.php">My Courses</a>
            <a href="manage-course-offerings.php">Course Offerings</a>
            
            <a href="manage-grades.php">
                Manage Grades
            <a href="manage-assignments.php">Manage Assignments</a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
        </nav>

    </header>

    <main class="attendance-main">

        <!-- Page Header -->
        <section class="attendance-hero">

            <div class="attendance-hero-content">

                <span class="attendance-hero-label">
                    FACULTY PORTAL
                </span>

                <h1>Attendance Management</h1>

                <p>
                    Record student attendance, manage lecture dates,
                    and keep track of your classes.
                </p>

            </div>

            <div class="attendance-hero-icon">
                📋
            </div>

        </section>

        <?php if ($notice): ?>

            <div
                class="attendance-notice <?= $notice['type'] === 'success'
                    ? 'success'
                    : 'error' ?>"
                role="status"
            >
                <?= h($notice['text']) ?>
            </div>

        <?php endif; ?>

        <!-- Class Information -->
        <section class="attendance-content">

            <div class="attendance-heading">

                <div>
                    <h2>Class Information</h2>
                    <p>Select a section and lecture date to record attendance.</p>
                </div>

            </div>

            <div class="attendance-form-card">

                <form method="get" class="attendance-filters">

                    <div class="attendance-field">

                        <label for="attendance-course">
                            Select Course / Section
                        </label>

                        <select
                            id="attendance-course"
                            name="section_id"
                            required
                        >

                            <option value="">Choose a section</option>

                            <?php foreach ($sections as $section): ?>

                                <option
                                    value="<?= (int)$section['id'] ?>"
                                    <?= (int)$section['id'] === (int)$sectionId
                                        ? 'selected'
                                        : '' ?>
                                >
                                    <?= h($section['course_code']) ?>
                                    -
                                    <?= h($section['course_name']) ?>
                                    (Section <?= h($section['section_number']) ?>)
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="attendance-field">

                        <label for="attendance-date">
                            Lecture Date
                        </label>

                        <input
                            type="date"
                            id="attendance-date"
                            name="session_date"
                            value="<?= h($selectedDate) ?>"
                            required
                        >

                    </div>

                    <div class="attendance-field">

                        <label for="attendance-time">
                            Lecture Start Time
                        </label>

                        <input
                            type="time"
                            id="attendance-time"
                            name="start_time"
                            value="<?= h($selectedTime) ?>"
                            required
                        >

                    </div>

                    <button
                        type="submit"
                        class="attendance-load-btn"
                    >
                        Load Students
                    </button>

                </form>

                <p class="attendance-session-note">
                    Select the same date and start time to view or
                    update previously saved attendance.
                </p>

            </div>

        </section>

        <!-- Students Attendance -->
        <section class="attendance-list-section">

            <div class="attendance-heading">

                <div>
                    <h2>Students Attendance</h2>
                    <p>Mark each student as present or absent.</p>
                </div>

                <span class="attendance-course-badge">

                    <?php if ($selectedSection): ?>

                        <?= h($selectedSection['course_code']) ?>
                        - Section
                        <?= h($selectedSection['section_number']) ?>

                    <?php else: ?>

                        Select a course

                    <?php endif; ?>

                </span>

            </div>

            <?php if ($selectedSection): ?>

                <div class="attendance-summary">

                    <span>
                        Students: <?= count($students) ?>
                    </span>

                    <span>
                        Present: <?= $presentCount ?>
                    </span>

                    <span>
                        Absent: <?= $absentCount ?>
                    </span>

                    <span>
                        <?= $existingSessionId
                            ? 'Existing Lecture'
                            : 'New Lecture' ?>
                    </span>

                </div>

            <?php endif; ?>

            <div class="attendance-table-card">

                <form
                    method="post"
                    id="attendance-save-form"
                    action="attendance.php"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="section_id"
                        value="<?= (int)$sectionId ?>"
                    >

                    <input
                        type="hidden"
                        name="session_date"
                        value="<?= h($selectedDate) ?>"
                    >

                    <input
                        type="hidden"
                        name="start_time"
                        value="<?= h($selectedTime) ?>"
                    >

                    <div class="attendance-table-wrapper">

                        <table class="attendance-table">

                            <thead>
                                <tr>
                                    <th>Student ID</th>
                                    <th>Student Name</th>
                                    <th>Present</th>
                                    <th>Absent</th>
                                </tr>
                            </thead>

                            <tbody id="attendance-body">

                                <?php if (!$selectedSection): ?>

                                    <tr>
                                        <td colspan="4" class="attendance-empty">
                                            Please select a course.
                                        </td>
                                    </tr>

                                <?php elseif (!$students): ?>

                                    <tr>
                                        <td colspan="4" class="attendance-empty">
                                            No students enrolled in this section.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($students as $student): ?>

                                        <?php
                                            $studentId = (int)$student['id'];
                                            $status = $attendanceRecords[$studentId]
                                                ?? null;
                                        ?>

                                        <tr>

                                            <td>
                                                <?= h(
                                                    $student['student_number']
                                                    ?: $studentId
                                                ) ?>
                                            </td>

                                            <td>
                                                <?= h($student['full_name']) ?>
                                            </td>

                                            <td>

                                                <input
                                                    type="radio"
                                                    class="attendance-radio"
                                                    name="status[<?= $studentId ?>]"
                                                    value="present"
                                                    aria-label="Present: <?= h($student['full_name']) ?>"
                                                    <?= $status === 'present'
                                                        ? 'checked'
                                                        : '' ?>
                                                    required
                                                >

                                            </td>

                                            <td>

                                                <input
                                                    type="radio"
                                                    class="attendance-radio"
                                                    name="status[<?= $studentId ?>]"
                                                    value="absent"
                                                    aria-label="Absent: <?= h($student['full_name']) ?>"
                                                    <?= $status === 'absent'
                                                        ? 'checked'
                                                        : '' ?>
                                                    required
                                                >

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <div class="attendance-table-footer">

                        <button
                            type="submit"
                            id="save-attendance"
                            class="save-attendance-btn"
                            <?= !$students ? 'disabled' : '' ?>
                        >
                            <?= $existingSessionId
                                ? 'Update Attendance'
                                : 'Save Attendance' ?>
                        </button>

                        <p
                            id="attendance-message"
                            class="attendance-message"
                            role="status"
                            aria-live="polite"
                        ></p>

                    </div>

                </form>

            </div>

        </section>

    </main>

    <script>
        const attendanceForm =
            document.getElementById('attendance-save-form');

        const attendanceMessage =
            document.getElementById('attendance-message');

        attendanceForm.addEventListener('submit', function(event) {

            const rows = document.querySelectorAll(
                '#attendance-body tr'
            );

            for (const row of rows) {

                const radios = row.querySelectorAll(
                    'input[type="radio"]'
                );

                if (!radios.length) {
                    continue;
                }

                const selected = Array.from(radios).some(
                    function(radio) {
                        return radio.checked;
                    }
                );

                if (!selected) {
                    event.preventDefault();

                    attendanceMessage.textContent =
                        'Please mark attendance for all students.';

                    return;
                }
            }

        });
    </script>

</body>
</html>

