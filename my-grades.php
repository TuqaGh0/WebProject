<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

$studentId = (int)($_SESSION['user_id'] ?? 0);

function h($value) {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Get courses enrolled by the logged-in student.
$stmt = $pdo->prepare("
    SELECT
        e.id AS enrollment_id,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        c.course_code,
        c.course_name
    FROM enrollments e
    INNER JOIN course_sections cs
        ON cs.id = e.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    WHERE e.student_id = ?
    ORDER BY
        cs.academic_year,
        cs.semester,
        c.course_name,
        cs.section_number
");

$stmt->execute([$studentId]);
$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Only published assessment components are retrieved.
// The query does not access final grades.
$marksStmt = $pdo->prepare("
    SELECT
        e.id AS enrollment_id,
        gc.component_name,
        gc.max_marks,
        scg.mark
    FROM enrollments e
    INNER JOIN grade_components gc
        ON gc.section_id = e.section_id
       AND gc.is_visible = 1
    LEFT JOIN student_component_grades scg
        ON scg.component_id = gc.id
       AND scg.enrollment_id = e.id
    WHERE e.student_id = ?
    ORDER BY gc.id
");

$marksStmt->execute([$studentId]);

$publishedMarks = [];

foreach ($marksStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $enrollmentId = (int)$row['enrollment_id'];

    $publishedMarks[$enrollmentId][] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Grades - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .my-grades-main {
            max-width: 1200px;
            margin: 35px auto;
            padding: 0 20px 60px;
        }

        .my-grades-hero {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            background: linear-gradient(135deg, #142d50, #2463b4);
            color: white;
            padding: 38px;
            border-radius: 20px;
            margin-bottom: 28px;
        }

        .my-grades-label {
            font-size: 12px;
            letter-spacing: 2px;
            color: #f5c76b;
            font-weight: bold;
        }

        .my-grades-hero > div:first-child {
            text-align: left;
        }

        .my-grades-hero .my-grades-label {
            display: block;
            text-align: left;
        }

        .my-grades-hero h1 {
            color: #ffffff !important;
            text-align: left;
            font-weight: 700;
            font-size: 32px;
            margin: 10px 0;
        }

        .my-grades-hero p {
            text-align: left;
            color: #ffffff;
            max-width: 600px;
            line-height: 1.7;
        }

        .my-grades-hero-icon {
            font-size: 65px;
        }

        .my-grades-heading {
            margin: 25px 0 18px;
        }

        .my-grades-heading h2 {
            color: #142d50;
            margin-bottom: 6px;
        }

        .my-grades-heading p {
            color: #64748b;
        }

        .my-grades-course {
            background: white;
            border-radius: 16px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 5px 20px rgba(20,45,80,.07);
        }

        .my-grades-course-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .my-grades-course h3 {
            color: #142d50;
            font-size: 21px;
            margin-bottom: 7px;
        }

        .my-grades-course-code {
            color: #64748b;
            font-size: 14px;
        }

        .my-grades-course-semester {
            color: #64748b;
            font-size: 13px;
            margin-top: 7px;
        }

        .my-grades-status {
            display: inline-block;
            padding: 8px 13px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .my-grades-published {
            background: #e6f7ed;
            color: #16723b;
        }

        .my-grades-pending {
            background: #fff4db;
            color: #9a6500;
        }

        .my-grades-table-wrapper {
            overflow-x: auto;
        }

        .my-grades-table {
            width: 100%;
            border-collapse: collapse;
        }

        .my-grades-table th,
        .my-grades-table td {
            padding: 14px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }

        .my-grades-table th {
            background: #f5f8fc;
            color: #173b70;
        }

        .my-grades-table td {
            color: #334155;
        }

        .my-grades-empty {
            padding: 25px;
            text-align: center;
            color: #64748b;
            background: #f8fafc;
            border-radius: 12px;
        }

        .my-grades-note {
            color: #64748b;
            font-size: 14px;
            line-height: 1.8;
            margin-top: 20px;
        }

        .my-grades-transcript-link {
            display: inline-block;
            margin-top: 12px;
            padding: 11px 18px;
            background: #173b70;
            color: white;
            border-radius: 10px;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
        }

        .my-grades-transcript-link:hover {
            background: #2463b4;
        }

        @media (max-width: 600px) {
            .my-grades-hero {
                padding: 25px;
            }

            .my-grades-hero-icon {
                display: none;
            }

            .my-grades-course {
                padding: 17px;
            }
        }
    </style>
</head>

<body class="dashboard-page">

<header class="navbar" id="main-navbar"></header>

<main class="my-grades-main">

    <!-- Page Header -->
    <section class="my-grades-hero">

        <div>
            <span class="my-grades-label">
                STUDENT PORTAL
            </span>

            <h1>My Grades</h1>

            <p>
                View your published assessment marks
                for each registered course.
            </p>
        </div>

        <div class="my-grades-hero-icon">
            📊
        </div>

    </section>

    <!-- Published Assessment Marks -->
    <section>

        <div class="my-grades-heading">
            <h2>Published Assessment Marks</h2>
            <p>
                Only assessment marks released by your
                instructor are displayed.
            </p>
        </div>

        <?php if (!$courses): ?>

            <div class="my-grades-empty">
                You are not enrolled in any courses yet.
            </div>

        <?php else: ?>

            <?php foreach ($courses as $course): ?>

                <?php
                    $enrollmentId = (int)$course['enrollment_id'];
                    $components = $publishedMarks[$enrollmentId] ?? [];
                ?>

                <div class="my-grades-course">

                    <div class="my-grades-course-header">

                        <div>
                            <h3>
                                <?= h($course['course_name']) ?>
                            </h3>

                            <span class="my-grades-course-code">
                                <?= h($course['course_code']) ?>
                                — Section
                                <?= h($course['section_number']) ?>
                            </span>

                            <p class="my-grades-course-semester">
                                <?= h($course['semester']) ?>
                                <?= h($course['academic_year']) ?>
                            </p>
                        </div>

                    </div>

                    <?php if (!$components): ?>

                        <p class="my-grades-empty">
                            No assessment marks have been
                            published yet.
                        </p>

                    <?php else: ?>

                        <div class="my-grades-table-wrapper">

                            <table class="my-grades-table">

                                <thead>
                                    <tr>
                                        <th>Assessment</th>
                                        <th>Your Mark</th>
                                        <th>Maximum Mark</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($components as $component): ?>

                                        <tr>

                                            <td>
                                                <?= h($component['component_name']) ?>
                                            </td>

                                            <td>
                                                <?php if ($component['mark'] === null): ?>
                                                    —
                                                <?php else: ?>
                                                    <?= h($component['mark']) ?>
                                                <?php endif; ?>
                                            </td>

                                            <td>
                                                <?= h($component['max_marks']) ?>
                                            </td>

                                            <td>
                                                <?php if ($component['mark'] === null): ?>

                                                    <span class="my-grades-status my-grades-pending">
                                                        Not Graded
                                                    </span>

                                                <?php else: ?>

                                                    <span class="my-grades-status my-grades-published">
                                                        Published
                                                    </span>

                                                <?php endif; ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

        <p class="my-grades-note">
            <strong>Note:</strong>
            This page shows only assessment marks
            published by your instructor.
            Final letter grades, course results,
            and cumulative GPA are available
            separately in the Academic Transcript.
        </p>

        <a href="transcript.php"
           class="my-grades-transcript-link">
            View Academic Transcript →
        </a>

    </section>

</main>

<script src="js/navbar.js"></script>

</body>
</html>

