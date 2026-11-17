
<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

$studentId = (int)$_SESSION['user_id'];

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Get enrolled sections and attendance statistics
$stmt = $pdo->prepare("
    SELECT
        cs.id AS section_id,
        cs.section_number,
        c.course_code,
        c.course_name,
        COUNT(DISTINCT CASE
            WHEN att.status IN ('present', 'absent')
            THEN att.session_id
        END) AS total_classes,
        COUNT(DISTINCT CASE
            WHEN att.status = 'present'
            THEN att.session_id
        END) AS total_present,
        COUNT(DISTINCT CASE
            WHEN att.status = 'absent'
            THEN att.session_id
        END) AS total_absent
    FROM enrollments e
    INNER JOIN course_sections cs
        ON cs.id = e.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    LEFT JOIN class_sessions sess
        ON sess.section_id = cs.id
    LEFT JOIN attendance att
        ON att.session_id = sess.id
       AND att.student_id = e.student_id
    WHERE e.student_id = ?
    GROUP BY
        cs.id,
        cs.section_number,
        c.course_code,
        c.course_name
    ORDER BY c.course_name, cs.section_number
");

$stmt->execute([$studentId]);
$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalClasses = 0;
$totalPresent = 0;
$totalAbsent = 0;

foreach ($courses as &$course) {
    $course['total_classes'] = (int)$course['total_classes'];
    $course['total_present'] = (int)$course['total_present'];
    $course['total_absent'] = (int)$course['total_absent'];

    $course['percentage'] =
        $course['total_classes'] > 0
        ? ($course['total_present'] / $course['total_classes']) * 100
        : 0;

    $totalClasses += $course['total_classes'];
    $totalPresent += $course['total_present'];
    $totalAbsent += $course['total_absent'];
}
unset($course);

$overallPercentage = $totalClasses > 0
    ? ($totalPresent / $totalClasses) * 100
    : 0;

// Get detailed lecture records for this student
$detailsStmt = $pdo->prepare("
    SELECT
        cs.id AS section_id,
        c.course_code,
        c.course_name,
        cs.section_number,
        sess.session_date,
        sess.start_time,
        att.status
    FROM attendance att
    INNER JOIN class_sessions sess
        ON sess.id = att.session_id
    INNER JOIN course_sections cs
        ON cs.id = sess.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    INNER JOIN enrollments e
        ON e.section_id = cs.id
       AND e.student_id = att.student_id
    WHERE att.student_id = ?
    ORDER BY sess.session_date DESC,
             sess.start_time DESC,
             c.course_name
");

$detailsStmt->execute([$studentId]);
$attendanceDetails = $detailsStmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Attendance - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .student-attendance-empty {
            padding: 28px;
            text-align: center;
            color: #64748b;
        }

        .student-attendance-course-extra {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: #64748b;
        }

        .student-attendance-details-section {
            margin-top: 25px;
        }

        .student-attendance-details-table {
            width: 100%;
            border-collapse: collapse;
        }

        .student-attendance-details-table th,
        .student-attendance-details-table td {
            padding: 15px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }

        .student-attendance-details-table th {
            color: #173b70;
            background: #f5f8fc;
        }

        .student-attendance-details-table td {
            color: #334155;
        }

        .student-attendance-record-present {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            background: #e6f7ed;
            color: #16723b;
            font-weight: 600;
            font-size: 12px;
        }

        .student-attendance-record-absent {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            background: #fff0f0;
            color: #bd3030;
            font-weight: 600;
            font-size: 12px;
        }

        .student-attendance-filter {
            padding: 10px 14px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font: inherit;
            background: white;
            color: #173b70;
            min-width: 190px;
        }

        .student-attendance-table-wrapper {
            overflow-x: auto;
        }

        .student-attendance-note {
            line-height: 1.7;
        }
    </style>
</head>

<body class="my-attendance-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-attendance-main">

        <!-- Hero Section -->
        <section class="student-attendance-hero">

            <div class="student-attendance-hero-content">

                <span class="student-attendance-label">
                    STUDENT PORTAL
                </span>

                <h1>My Attendance</h1>

                <p>
                    Monitor your class attendance, review
                    your absence records, and stay informed
                    about your attendance status.
                </p>

            </div>

            <div class="student-attendance-hero-icon">
                📋
            </div>

        </section>

        <!-- Attendance Overview -->
        <section class="student-attendance-content">

            <div class="student-attendance-heading">

                <h2>Attendance Overview</h2>

                <p>
                    A summary of your attendance
                    across all courses.
                </p>

            </div>

            <div class="student-attendance-summary">

                <div class="student-attendance-summary-card">

                    <span class="student-attendance-card-icon">
                        📚
                    </span>

                    <h3>Total Classes</h3>

                    <strong id="total-classes">
                        <?= $totalClasses ?>
                    </strong>

                </div>

                <div class="student-attendance-summary-card">

                    <span class="student-attendance-card-icon">
                        ✅
                    </span>

                    <h3>Classes Attended</h3>

                    <strong id="total-present">
                        <?= $totalPresent ?>
                    </strong>

                </div>

                <div class="student-attendance-summary-card">

                    <span class="student-attendance-card-icon">
                        📅
                    </span>

                    <h3>Classes Missed</h3>

                    <strong id="total-absent">
                        <?= $totalAbsent ?>
                    </strong>

                </div>

                <div class="student-attendance-summary-card">

                    <span class="student-attendance-card-icon">
                        📊
                    </span>

                    <h3>Overall Attendance</h3>

                    <strong id="overall-attendance">
                        <?= number_format($overallPercentage, 1) ?>%
                    </strong>

                </div>

            </div>

        </section>

        <!-- Course Attendance -->
        <section class="student-attendance-content">

            <div class="student-attendance-heading-row">

                <div class="student-attendance-heading">

                    <h2>Course Attendance</h2>

                    <p>
                        Detailed attendance statistics
                        for each enrolled course section.
                    </p>

                </div>

                <span class="student-attendance-count">
                    <?= count($courses) ?>
                    <?= count($courses) === 1 ? 'Course' : 'Courses' ?>
                </span>

            </div>

            <div class="student-attendance-table-card">

                <div class="student-attendance-table-wrapper">

                    <table class="student-attendance-table">

                        <thead>
                            <tr>
                                <th>Course Name</th>
                                <th>Total Classes</th>
                                <th>Present</th>
                                <th>Absent</th>
                                <th>Attendance %</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody id="attendance-body">

                            <?php if (!$courses): ?>

                                <tr>
                                    <td
                                        colspan="6"
                                        class="student-attendance-empty"
                                    >
                                        You are not enrolled in any courses.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($courses as $course): ?>

                                    <?php
                                        $percentage = $course['percentage'];
                                        $hasRecords = $course['total_classes'] > 0;

                                        $isGood = $percentage >= 75;
                                        $statusClass = $isGood
                                            ? 'good'
                                            : 'warning';

                                        $statusLabel = !$hasRecords
                                            ? 'No Records'
                                            : ($isGood ? 'Good' : 'Warning');
                                    ?>

                                    <tr>

                                        <td class="student-attendance-course-name">

                                            <?= h($course['course_name']) ?>

                                            <span class="student-attendance-course-extra">
                                                <?= h($course['course_code']) ?>
                                                — Section
                                                <?= h($course['section_number']) ?>
                                            </span>

                                        </td>

                                        <td>
                                            <?= $course['total_classes'] ?>
                                        </td>

                                        <td>
                                            <?= $course['total_present'] ?>
                                        </td>

                                        <td>
                                            <?= $course['total_absent'] ?>
                                        </td>

                                        <td>

                                            <div class="student-attendance-percentage">

                                                <strong>
                                                    <?= number_format($percentage, 1) ?>%
                                                </strong>

                                                <div class="student-attendance-progress-track">

                                                    <div
                                                        class="student-attendance-progress-bar <?= $statusClass ?>"
                                                        style="width: <?= number_format($percentage, 1, '.', '') ?>%;"
                                                    ></div>

                                                </div>

                                            </div>

                                        </td>

                                        <td>

                                            <?php if (!$hasRecords): ?>

                                                <span class="student-attendance-status">
                                                    No Records
                                                </span>

                                            <?php else: ?>

                                                <span class="student-attendance-status <?= $statusClass ?>">
                                                    <?= $statusLabel ?>
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <p class="student-attendance-note">
                <strong>Note:</strong>
                Attendance below 75% is marked as Warning.
                Only lectures with recorded attendance are included
                in these statistics.
            </p>

        </section>

        <!-- Lecture Attendance History -->
        <section class="student-attendance-content student-attendance-details-section">

            <div class="student-attendance-heading-row">

                <div class="student-attendance-heading">

                    <h2>Attendance History</h2>

                    <p>
                        View your attendance status for
                        each recorded lecture.
                    </p>

                </div>

                <select
                    id="attendance-course-filter"
                    class="student-attendance-filter"
                    aria-label="Filter attendance by course"
                >

                    <option value="all">
                        All Courses
                    </option>

                    <?php foreach ($courses as $course): ?>

                        <option value="<?= (int)$course['section_id'] ?>">
                            <?= h($course['course_code']) ?>
                            - Section
                            <?= h($course['section_number']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="student-attendance-table-card">

                <div class="student-attendance-table-wrapper">

                    <table class="student-attendance-details-table">

                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Lecture Date</th>
                                <th>Start Time</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody id="attendance-history-body">

                            <?php if (!$attendanceDetails): ?>

                                <tr>
                                    <td
                                        colspan="4"
                                        class="student-attendance-empty"
                                    >
                                        No attendance records available yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($attendanceDetails as $record): ?>

                                    <tr
                                        class="attendance-history-row"
                                        data-section="<?= (int)$record['section_id'] ?>"
                                    >

                                        <td>
                                            <?= h($record['course_name']) ?>

                                            <span class="student-attendance-course-extra">
                                                <?= h($record['course_code']) ?>
                                                — Section
                                                <?= h($record['section_number']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= h($record['session_date']) ?>
                                        </td>

                                        <td>
                                            <?= h(substr($record['start_time'], 0, 5)) ?>
                                        </td>

                                        <td>

                                            <?php if ($record['status'] === 'present'): ?>

                                                <span class="student-attendance-record-present">
                                                    Present
                                                </span>

                                            <?php else: ?>

                                                <span class="student-attendance-record-absent">
                                                    Absent
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

                <p
                    id="attendance-filter-empty"
                    class="student-attendance-empty"
                    hidden
                >
                    No attendance records for this course.
                </p>

            </div>

        </section>

    </main>

    <script>
        const courseFilter =
            document.getElementById('attendance-course-filter');

        const historyRows =
            document.querySelectorAll('.attendance-history-row');

        const emptyMessage =
            document.getElementById('attendance-filter-empty');

        courseFilter.addEventListener('change', function() {

            const selectedSection = courseFilter.value;
            let visibleCount = 0;

            historyRows.forEach(function(row) {

                const visible =
                    selectedSection === 'all' ||
                    row.dataset.section === selectedSection;

                row.hidden = !visible;

                if (visible) {
                    visibleCount++;
                }

            });

            emptyMessage.hidden =
                visibleCount > 0 ||
                selectedSection === 'all';

        });
    </script>

    <!-- Shared Student Navbar -->
    <script src="js/navbar.js"></script>

</body>
</html>
