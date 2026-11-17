
<?php
require_once __DIR__ . "/config/doctor-auth.php";
require_once __DIR__ . "/config/db.php";

$doctorId = $_SESSION["user_id"];

// Get courses assigned to the logged-in doctor
$stmt = $pdo->prepare("
    SELECT
        c.id,
        c.course_code,
        c.course_name,
        c.credit_hours,
        cs.id AS section_id,
        cs.section_number,
        COUNT(DISTINCT e.student_id) AS student_count
    FROM courses c
    LEFT JOIN course_sections cs
        ON cs.course_id = c.id
        AND cs.doctor_id = :section_doctor_id
    LEFT JOIN enrollments e
        ON e.section_id = cs.id
    WHERE c.doctor_id = :course_doctor_id
    GROUP BY
        c.id,
        c.course_code,
        c.course_name,
        c.credit_hours,
        cs.id,
        cs.section_number
    ORDER BY c.course_code, cs.section_number
");

$stmt->execute([
    "section_doctor_id" => $doctorId,
    "course_doctor_id" => $doctorId
]);

$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
$courseCount = count(array_unique(array_column($courses, "id")));
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Teaching Courses - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
</head>

<body class="doctor-courses-page">

    <!-- Doctor Navbar -->
    <header class="navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
             <a href="manage-course-offerings.php">
                Course Offerings
            </a>

            <a href="manage-grades.php">
                Manage Grades
            </a>
            <a href="manage-assignments.php">Manage Assignments</a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
        </nav>

    </header>

    <main class="doctor-courses-main">

        <!-- Page Header -->
        <section class="doctor-courses-hero">

            <div class="doctor-courses-hero-content">

                <span class="doctor-courses-label">
                    FACULTY PORTAL
                </span>

                <h1>My Teaching Courses</h1>

                <p>
                    View your assigned courses, explore course details,
                    and manage your enrolled students.
                </p>

            </div>

            <div class="doctor-courses-hero-icon">
                📚
            </div>

        </section>

        <!-- Courses Section -->
        <section class="doctor-courses-content">

            <div class="doctor-courses-heading">

                <div>
                    <h2>Teaching Courses</h2>
                    <p>Overview of your current teaching courses.</p>
                </div>

                <span class="doctor-courses-count">
                    <?php echo $courseCount; ?>
                    <?php echo $courseCount === 1 ? "Course" : "Courses"; ?>
                </span>

            </div>

            <!-- Courses Table Card -->
            <div class="doctor-courses-table-card">

                <div class="doctor-courses-table-wrapper">

                    <table class="doctor-courses-table">

                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th>Credit Hours</th>
                                <th>Section</th>
                                <th>Enrolled Students</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($courses)): ?>

                                <tr>
                                    <td colspan="6" style="text-align:center; padding:25px;">
                                        No courses assigned yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($courses as $course): ?>

                                    <tr>
                                        <td>
                                            <span class="doctor-course-code">
                                                <?php
                                                echo htmlspecialchars($course["course_code"]);
                                                ?>
                                            </span>
                                        </td>

                                        <td class="doctor-course-name">
                                            <?php
                                            echo htmlspecialchars($course["course_name"]);
                                            ?>
                                        </td>

                                        <td>
                                            <?php echo (int)$course["credit_hours"]; ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo $course["section_number"] !== null
                                                ? htmlspecialchars((string)$course["section_number"])
                                                : "Not assigned";
                                            ?>
                                        </td>

                                        <td>
                                            <span class="doctor-students-count">
                                                <?php echo (int)$course["student_count"]; ?>
                                                Students
                                            </span>
                                        </td>

                                        <td>
                                            <?php if ($course["section_id"] !== null): ?>

                                                <a
                                                    href="doctor-students.php?course=<?php
                                                        echo urlencode($course["course_code"]);
                                                    ?>&section=<?php
                                                        echo (int)$course["section_id"];
                                                    ?>"
                                                    class="view-students-btn"
                                                >
                                                    View Students →
                                                </a>

                                            <?php else: ?>

                                                <span>No section yet</span>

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

</body>
</html>

