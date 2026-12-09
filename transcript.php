<?php
require_once __DIR__ . "/config/student-auth.php";
require_once __DIR__ . "/config/db.php";

$studentId = (int)($_SESSION['user_id'] ?? 0);

function h($value) {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Student information
$studentStmt = $pdo->prepare("
    SELECT
        u.full_name,
        u.student_number,
        m.major_name
    FROM users u
    LEFT JOIN majors m ON m.id = u.major_id
    WHERE u.id = ?
      AND u.role = 'student'
    LIMIT 1
");

$studentStmt->execute([$studentId]);
$student = $studentStmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    http_response_code(403);
    exit('Student account not found.');
}

// Official course grades
$gradesStmt = $pdo->prepare("
    SELECT
        c.course_code,
        c.course_name,
        c.credit_hours,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        g.final_mark,
        g.letter_grade,
        g.grade_points
    FROM enrollments e
    INNER JOIN course_sections cs
        ON cs.id = e.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    INNER JOIN grades g
        ON g.enrollment_id = e.id
    WHERE e.student_id = ?
    ORDER BY
        cs.academic_year,
        cs.semester,
        c.course_code
");

$gradesStmt->execute([$studentId]);
$completedCourses = $gradesStmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate academic statistics
$earnedHours = 0;
$attemptedHours = 0;
$totalQualityPoints = 0;
$passedCourses = 0;
$failedCourses = 0;

foreach ($completedCourses as &$course) {
    $hours = (int)$course['credit_hours'];
    $finalMark = (float)$course['final_mark'];
    $gradePoints = (float)$course['grade_points'];

    $course['result'] = $finalMark >= 60
        ? 'Pass'
        : 'Fail';

    // Failed courses do not earn credit hours.
    if ($course['result'] === 'Pass') {
        $earnedHours += $hours;
        $passedCourses++;
    } else {
        $failedCourses++;
    }

    // Both passed and failed graded courses count toward GPA.
    $attemptedHours += $hours;
    $totalQualityPoints += $gradePoints * $hours;
}
unset($course);

$cumulativeGpa = $attemptedHours > 0
    ? $totalQualityPoints / $attemptedHours
    : 0;

// This is a project display label, not an official
// university academic-standing classification.
if ($attemptedHours === 0) {
    $academicStanding = 'Not Available';
} elseif ($cumulativeGpa >= 2.00) {
    $academicStanding = 'Good Standing';
} else {
    $academicStanding = 'Needs Improvement';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Academic Transcript - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .transcript-result {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }

        .transcript-pass {
            background: #e6f7ed;
            color: #16723b;
        }

        .transcript-fail {
            background: #fff0f0;
            color: #bd3030;
        }

        .transcript-empty {
            padding: 30px;
            text-align: center;
            color: #64748b;
        }

        .student-transcript-table-wrapper {
            overflow-x: auto;
        }

        .transcript-semester {
            font-size: 12px;
            color: #64748b;
            display: block;
            margin-top: 5px;
        }

        .transcript-gpa-empty {
            color: #64748b;
        }
    </style>
</head>

<body class="transcript-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-transcript-main">

        <!-- Hero Section -->
        <section class="student-transcript-hero">

            <div class="student-transcript-hero-content">

                <span class="student-transcript-label">
                    STUDENT PORTAL
                </span>

                <h1>Academic Transcript</h1>

                <p>
                    Review your completed courses, academic
                    grades, earned credit hours, and
                    cumulative GPA.
                </p>

            </div>

            <div class="student-transcript-hero-icon">
                📄
            </div>

        </section>

        <!-- Student Information -->
        <section class="student-transcript-content">

            <div class="student-transcript-heading">
                <h2>Student Information</h2>
                <p>
                    Your academic profile and enrollment details.
                </p>
            </div>

            <div class="student-transcript-info-card">

                <div class="student-transcript-info-grid">

                    <div class="student-transcript-info-item">
                        <span>Student Name</span>
                        <strong>
                            <?= h($student['full_name']) ?>
                        </strong>
                    </div>

                    <div class="student-transcript-info-item">
                        <span>Student ID</span>
                        <strong>
                            <?= h($student['student_number']) ?>
                        </strong>
                    </div>

                    <div class="student-transcript-info-item">
                        <span>Major</span>
                        <strong>
                            <?= h($student['major_name'] ?? 'Not Specified') ?>
                        </strong>
                    </div>

                    <div class="student-transcript-info-item">
                        <span>Academic Status</span>
                        <strong class="student-transcript-active">
                            Active
                        </strong>
                    </div>

                </div>

            </div>

        </section>

        <!-- Completed Courses -->
        <section class="student-transcript-content">

            <div class="student-transcript-heading-row">

                <div class="student-transcript-heading">

                    <h2>Completed Courses</h2>

                    <p>
                        Final letter grades and results
                        for graded courses.
                    </p>

                </div>

                <span class="student-transcript-count">
                    <?= count($completedCourses) ?>
                    <?= count($completedCourses) === 1
                        ? 'Course'
                        : 'Courses' ?>
                </span>

            </div>

            <div class="student-transcript-table-card">

                <div class="student-transcript-table-wrapper">

                    <table class="student-transcript-table">

                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th>Credit Hours</th>
                                <th>Final Grade</th>
                                <th>Grade Points</th>
                                <th>Result</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$completedCourses): ?>

                                <tr>
                                    <td colspan="6"
                                        class="transcript-empty">
                                        No final course grades
                                        are available yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($completedCourses as $course): ?>

                                    <tr>

                                        <td>
                                            <span class="student-transcript-code">
                                                <?= h($course['course_code']) ?>
                                            </span>
                                        </td>

                                        <td class="student-transcript-course-name">

                                            <?= h($course['course_name']) ?>

                                            <span class="transcript-semester">
                                                <?= h($course['semester']) ?>
                                                <?= h($course['academic_year']) ?>
                                                — Section
                                                <?= h($course['section_number']) ?>
                                            </span>

                                        </td>

                                        <td>
                                            <?= (int)$course['credit_hours'] ?>
                                        </td>

                                        <td>
                                            <span class="student-transcript-grade">
                                                <?= h($course['letter_grade']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= number_format(
                                                (float)$course['grade_points'],
                                                2
                                            ) ?>
                                        </td>

                                        <td>

                                            <?php if ($course['result'] === 'Pass'): ?>

                                                <span class="transcript-result transcript-pass">
                                                    Pass
                                                </span>

                                            <?php else: ?>

                                                <span class="transcript-result transcript-fail">
                                                    Fail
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

        </section>

        <!-- Academic Summary -->
        <section class="student-transcript-content">

            <div class="student-transcript-heading">

                <h2>Academic Summary</h2>

                <p>
                    An overview of your academic progress.
                </p>

            </div>

            <div class="student-transcript-summary">

                <div class="student-transcript-summary-card">

                    <span class="student-transcript-summary-icon">
                        📚
                    </span>

                    <h3>Completed Credit Hours</h3>

                    <p>
                        <?= $earnedHours ?>
                    </p>

                </div>

                <div class="student-transcript-summary-card">

                    <span class="student-transcript-summary-icon">
                        🎓
                    </span>

                    <h3>Cumulative GPA</h3>

                    <p>
                        <?php if ($attemptedHours > 0): ?>

                            <?= number_format($cumulativeGpa, 2) ?>

                        <?php else: ?>

                            —

                        <?php endif; ?>

                        <small>/ 4.00</small>
                    </p>

                </div>

                <div class="student-transcript-summary-card">

                    <span class="student-transcript-summary-icon">
                        ⭐
                    </span>

                    <h3>Academic Standing</h3>

                    <p class="student-transcript-standing">

                        <?= h($academicStanding) ?>

                    </p>

                </div>

            </div>

            <p class="student-transcript-note">

                <strong>Note:</strong>
                Final course grades are displayed as letters
                and Pass/Fail results. Numeric final marks
                out of 100 are not shown.

                Only courses with completed final grades
                are included in GPA calculations.
                Failed courses count toward attempted
                credit hours but do not earn completed
                credit hours.

            </p>

        </section>

    </main>

    <!-- Shared Student Navbar -->
    <script src="js/navbar.js"></script>

</body>
</html>
