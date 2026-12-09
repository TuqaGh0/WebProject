<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

$studentId = (int) $_SESSION['user_id'];

function escapeHtml($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Get student information and major
$stmt = $pdo->prepare("
    SELECT
        u.full_name,
        u.student_number,
        m.id AS major_id,
        m.major_name,
        f.faculty_name
    FROM users u
    LEFT JOIN majors m ON u.major_id = m.id
    LEFT JOIN faculties f ON m.faculty_id = f.id
    WHERE u.id = ? AND u.role = 'student'
");
$stmt->execute([$studentId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    exit('Student not found.');
}

$studyPlan = [];
$totalHours = 0;
$completedHours = 0;
$passedCourses = 0;
$failedCourses = 0;

if (!empty($student['major_id'])) {

    // Get all courses in the student's major
    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.course_code,
            c.course_name,
            c.credit_hours,
            mc.study_year,
            mc.suggested_semester
        FROM major_courses mc
        JOIN courses c ON c.id = mc.course_id
        WHERE mc.major_id = ?
        ORDER BY
            mc.study_year,
            mc.suggested_semester,
            c.course_code
    ");

    $stmt->execute([$student['major_id']]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get student's final grades
    $stmt = $pdo->prepare("
        SELECT
            e.course_id,
            g.final_mark
        FROM enrollments e
        JOIN grades g ON g.enrollment_id = e.id
        WHERE e.student_id = ?
          AND g.final_mark IS NOT NULL
    ");

    $stmt->execute([$studentId]);
    $grades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $courseResults = [];

    foreach ($grades as $grade) {
        $courseId = (int)$grade['course_id'];
        $mark = (float)$grade['final_mark'];

        if (!isset($courseResults[$courseId])) {
            $courseResults[$courseId] = [
                'passed' => false,
                'failed' => false
            ];
        }

        if ($mark >= 60) {
            $courseResults[$courseId]['passed'] = true;
        } else {
            $courseResults[$courseId]['failed'] = true;
        }
    }

    foreach ($courses as $course) {
        $courseId = (int)$course['id'];
        $hours = (int)$course['credit_hours'];

        $totalHours += $hours;

        $status = 'not-taken';

        if (isset($courseResults[$courseId])) {
            if ($courseResults[$courseId]['passed']) {
                $status = 'passed';
                $completedHours += $hours;
                $passedCourses++;
            } elseif ($courseResults[$courseId]['failed']) {
                $status = 'failed';
                $failedCourses++;
            }
        }

        $course['status'] = $status;

        $year = (int)$course['study_year'];
        $semester = (int)$course['suggested_semester'];

        $studyPlan[$year][$semester][] = $course;
    }
}

$remainingHours = max(0, $totalHours - $completedHours);

$progress = $totalHours > 0
    ? round(($completedHours / $totalHours) * 100, 1)
    : 0;

function statusLabel($status) {
    if ($status === 'passed') {
        return '✓ Passed';
    }

    if ($status === 'failed') {
        return '✕ Failed';
    }

    return '● Not Taken';
}

function yearLabel($year) {
    $labels = [
        1 => 'First Year',
        2 => 'Second Year',
        3 => 'Third Year',
        4 => 'Fourth Year',
        5 => 'Fifth Year',
        6 => 'Sixth Year'
    ];

    return $labels[$year] ?? 'Year ' . $year;
}

function semesterLabel($semester) {
    if ($semester === 1) {
        return 'First Semester';
    }

    if ($semester === 2) {
        return 'Second Semester';
    }

    return 'Semester ' . $semester;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Study Plan | Smart University</title>
<style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f7fc;
            color: #24344d;
        }

        .navbar {
            background: #193c6c;
            padding: 18px 7%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .logo {
            color: white;
            font-size: 22px;
            font-weight: bold;
            text-decoration: none;
        }

        .nav-links {
            display: flex;
            gap: 22px;
            flex-wrap: wrap;
        }

        .nav-links a {
            color: white;
            text-decoration: none;
            font-size: 14px;
        }

        .nav-links a:hover {
            color: #bcd6ff;
        }

        .container {
            max-width: 1150px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-title {
            text-align: center;
            margin-bottom: 30px;
        }

        .page-title h1 {
            color: #193c6c;
            margin-bottom: 10px;
        }

        .page-title p {
            color: #66758b;
        }

        .info-card {
            background: white;
            border-radius: 14px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
        }

        .student-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
        }

        .info-label {
            color: #7b8798;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .info-value {
            color: #193c6c;
            font-size: 16px;
            font-weight: bold;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 20px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            border-radius: 14px;
            padding: 25px;
            text-align: center;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
        }

        .stat-card h2 {
            margin: 0 0 10px;
            font-size: 30px;
            color: #193c6c;
        }

        .stat-card p {
            margin: 0;
            color: #718096;
            font-size: 14px;
        }

        .progress-title {
            display: flex;
            justify-content: space-between;
            margin-bottom: 12px;
            font-weight: bold;
            color: #193c6c;
        }

        .progress-bar {
            height: 16px;
            background: #e5ebf3;
            border-radius: 20px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #28a745;
            border-radius: 20px;
            transition: width 0.3s;
        }

        .legend {
            display: flex;
            gap: 20px;
            flex-wrap: wrap;
            margin-top: 20px;
            font-size: 14px;
        }

        .legend span {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .dot {
            width: 12px;
            height: 12px;
            display: inline-block;
            border-radius: 50%;
        }

        .green {
            background: #28a745;
        }

        .red {
            background: #dc3545;
        }

        .yellow {
            background: #f4b400;
        }

        .year-section {
            margin-bottom: 35px;
        }

        .year-title {
            background: #193c6c;
            color: white;
            padding: 15px 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }

        .semester-title {
            color: #193c6c;
            margin: 25px 0 15px;
            font-size: 19px;
        }

        .courses-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 16px;
        }

        .course-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            border-left: 6px solid #f4b400;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
        }

        .course-card.passed {
            border-left-color: #28a745;
            background: #f0fff4;
        }

        .course-card.failed {
            border-left-color: #dc3545;
            background: #fff1f2;
        }

        .course-card.not-taken {
            border-left-color: #f4b400;
            background: #fffdf0;
        }

        .course-code {
            color: #66758b;
            font-size: 13px;
            margin-bottom: 10px;
        }

        .course-name {
            font-weight: bold;
            font-size: 17px;
            color: #193c6c;
            margin-bottom: 15px;
        }

        .course-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            font-size: 13px;
        }

        .status {
            font-weight: bold;
        }

        .status.passed {
            color: #28a745;
        }

        .status.failed {
            color: #dc3545;
        }

        .status.not-taken {
            color: #b8860b;
        }

        .empty-message {
            text-align: center;
            background: white;
            padding: 40px;
            border-radius: 12px;
            color: #66758b;
        }

        @media (max-width: 600px) {
            .navbar {
                padding: 15px 20px;
            }

            .container {
                margin-top: 20px;
            }

            .page-title h1 {
                font-size: 25px;
            }
        }

        #main-navbar { padding: 20px 2.5%; gap: 30px; }
        #main-navbar .logo { white-space: nowrap; flex-shrink: 0; font-size: 26px; }
        #main-navbar .nav-links { flex: 1; gap: 12px; min-width: 0; justify-content: space-between; }
        #main-navbar .nav-links a { white-space: nowrap; margin: 0; font-size: 16px; }
        @media (min-width: 1100px) {
            #main-navbar { flex-wrap: nowrap; }
            #main-navbar .nav-links { flex-wrap: nowrap; overflow-x: auto; }
        }
        @media (max-width: 1099px) {
            #main-navbar { flex-direction: column; }
            #main-navbar .nav-links { justify-content: center; flex-wrap: wrap; }
        }
    </style>
</head>

<body>

    <header class="navbar" id="main-navbar"></header>

    <div class="container">

        <div class="page-title">
            <h1>My Study Plan</h1>
            <p>Track your academic progress and completed courses</p>
        </div>

        <div class="info-card">
            <div class="student-info">

                <div>
                    <div class="info-label">Student Name</div>
                    <div class="info-value">
                        <?= escapeHtml($student['full_name']) ?>
                    </div>
                </div>

                <div>
                    <div class="info-label">Student Number</div>
                    <div class="info-value">
                        <?= escapeHtml($student['student_number'] ?? '-') ?>
                    </div>
                </div>

                <div>
                    <div class="info-label">Faculty</div>
                    <div class="info-value">
                        <?= escapeHtml($student['faculty_name'] ?? 'Not Assigned') ?>
                    </div>
                </div>

                <div>
                    <div class="info-label">Major</div>
                    <div class="info-value">
                        <?= escapeHtml($student['major_name'] ?? 'Not Assigned') ?>
                    </div>
                </div>

            </div>
        </div>

        <?php if (empty($student['major_id'])): ?>

            <div class="empty-message">
                Your major has not been assigned yet.
                Please contact the university administration.
            </div>

        <?php else: ?>

            <div class="stats">

                <div class="stat-card">
                    <h2><?= $totalHours ?></h2>
                    <p>Total Credit Hours</p>
                </div>

                <div class="stat-card">
                    <h2><?= $completedHours ?></h2>
                    <p>Completed Hours</p>
                </div>

                <div class="stat-card">
                    <h2><?= $remainingHours ?></h2>
                    <p>Remaining Hours</p>
                </div>

                <div class="stat-card">
                    <h2><?= $progress ?>%</h2>
                    <p>Study Plan Progress</p>
                </div>

            </div>

            <div class="info-card">

                <div class="progress-title">
                    <span>Academic Progress</span>
                    <span><?= $progress ?>%</span>
                </div>

                <div class="progress-bar">
                    <div
                        class="progress-fill"
                        style="width: <?= $progress ?>%;">
                    </div>
                </div>

                <div class="legend">
                    <span><i class="dot green"></i> Passed</span>
                    <span><i class="dot red"></i> Failed</span>
                    <span><i class="dot yellow"></i> Not Taken</span>
                </div>

            </div>

            <?php if (empty($studyPlan)): ?>

                <div class="empty-message">
                    No courses have been added to your study plan yet.
                </div>

            <?php else: ?>

                <?php foreach ($studyPlan as $year => $semesters): ?>

                    <section class="year-section">

                        <h2 class="year-title">
                            <?= escapeHtml(yearLabel($year)) ?>
                        </h2>

                        <?php foreach ($semesters as $semester => $courses): ?>

                            <h3 class="semester-title">
                                <?= escapeHtml(semesterLabel($semester)) ?>
                            </h3>

                            <div class="courses-grid">

                                <?php foreach ($courses as $course): ?>

                                    <div class="course-card <?= escapeHtml($course['status']) ?>">

                                        <div class="course-code">
                                            <?= escapeHtml($course['course_code']) ?>
                                        </div>

                                        <div class="course-name">
                                            <?= escapeHtml($course['course_name']) ?>
                                        </div>

                                        <div class="course-bottom">

                                            <span>
                                                <?= (int)$course['credit_hours'] ?>
                                                Credit Hours
                                            </span>

                                            <span class="status <?= escapeHtml($course['status']) ?>">
                                                <?= escapeHtml(statusLabel($course['status'])) ?>
                                            </span>

                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                        <?php endforeach; ?>

                    </section>

                <?php endforeach; ?>

            <?php endif; ?>

        <?php endif; ?>

    </div>

    <script src="js/navbar.js"></script>
    <script>
        function sizeStudyPlanNavbar() {
            const bar = document.getElementById('main-navbar');
            const nav = bar.querySelector('.nav-links');
            const logo = bar.querySelector('.logo');
            if (!nav || !logo) return;
            const wide = window.innerWidth >= 1100;
            bar.style.setProperty('gap', '30px', 'important');
            bar.style.setProperty('padding', '20px 2.5%', 'important');
            logo.style.setProperty('font-size', '26px', 'important');
            nav.style.setProperty('flex', '1', 'important');
            nav.style.setProperty('justify-content', wide ? 'space-between' : 'center', 'important');
            nav.querySelectorAll('a').forEach(a => a.style.setProperty('font-size', '16px', 'important'));
        }
        document.addEventListener('DOMContentLoaded', sizeStudyPlanNavbar);
        window.addEventListener('resize', () => requestAnimationFrame(sizeStudyPlanNavbar));
    </script>
</body>
</html>
