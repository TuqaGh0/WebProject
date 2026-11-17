
<?php
require_once __DIR__ . "/config/doctor-auth.php";
require_once __DIR__ . "/config/db.php";

$doctorId = (int) $_SESSION["user_id"];
$sectionId = filter_input(INPUT_GET, "section", FILTER_VALIDATE_INT);

$course = null;
$students = [];

if ($sectionId && $sectionId > 0) {

    // Get the section only if it belongs to this doctor
    $stmt = $pdo->prepare("
        SELECT
            c.id AS course_id,
            c.course_code,
            c.course_name,
            cs.id AS section_id,
            cs.section_number,
            cs.semester,
            cs.academic_year
        FROM course_sections cs
        JOIN courses c ON c.id = cs.course_id
        WHERE cs.id = ?
          AND cs.doctor_id = ?
          AND c.doctor_id = ?
    ");

    $stmt->execute([
        $sectionId,
        $doctorId,
        $doctorId
    ]);

    $course = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($course) {

        // Get students enrolled in this section
        $stmt = $pdo->prepare("
            SELECT
                u.id,
                u.student_number,
                u.full_name
            FROM enrollments e
            JOIN users u ON u.id = e.student_id
            WHERE e.section_id = ?
              AND e.course_id = ?
              AND u.role = 'student'
            ORDER BY u.full_name
        ");

        $stmt->execute([
            $sectionId,
            $course["course_id"]
        ]);

        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$studentCount = count($students);

function escapeHtml($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrolled Students - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
</head>

<body class="doctor-students-page">

    <!-- Doctor Navbar -->
    <header class="navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
            <a href="doctor-courses.php">My Courses</a>
            <a href="manage-assignments.php">Manage Assignments</a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
            
            <a href="manage-grades.php">
                Manage Grades
            </a>
        </nav>

    </header>

    <main class="doctor-students-main">

        <!-- Page Header -->
        <section class="doctor-students-hero">

            <div class="doctor-students-hero-content">

                <span class="doctor-students-label">
                    FACULTY PORTAL
                </span>

                <h1>Enrolled Students</h1>

                <p>
                    View students enrolled in your teaching courses
                    and explore their academic information.
                </p>

            </div>

            <div class="doctor-students-hero-icon">
                👩‍🎓
            </div>

        </section>

        <!-- Course Information -->
        <section class="doctor-students-content">

            <div class="doctor-students-heading">

                <div>
                    <h2>Course Information</h2>
                    <p>Details of the selected teaching course.</p>
                </div>

                <span class="doctor-students-semester">
                    <?php if ($course): ?>
                        <?php
                        echo escapeHtml(
                            $course["semester"] . " " .
                            $course["academic_year"]
                        );
                        ?>
                    <?php else: ?>
                        --
                    <?php endif; ?>
                </span>

            </div>

            <div class="doctor-course-info-card">

                <div class="doctor-course-info-item">

                    <span class="doctor-info-label">
                        Course Code
                    </span>

                    <strong id="course-code">
                        <?php
                        echo $course
                            ? escapeHtml($course["course_code"])
                            : "--";
                        ?>
                    </strong>

                </div>

                <div class="doctor-course-info-item">

                    <span class="doctor-info-label">
                        Course Name
                    </span>

                    <strong id="course-name">
                        <?php
                        echo $course
                            ? escapeHtml($course["course_name"])
                            : "--";
                        ?>
                    </strong>

                </div>

                <div class="doctor-course-info-item">

                    <span class="doctor-info-label">
                        Section
                    </span>

                    <strong id="section-number">
                        <?php
                        echo $course
                            ? escapeHtml($course["section_number"])
                            : "--";
                        ?>
                    </strong>

                </div>

                <div class="doctor-course-info-item">

                    <span class="doctor-info-label">
                        Enrolled Students
                    </span>

                    <strong id="students-total">
                        <?php echo $course ? $studentCount : "--"; ?>
                    </strong>

                </div>

            </div>

        </section>

        <!-- Students List -->
        <section class="doctor-students-list-section">

            <div class="doctor-students-heading">

                <div>
                    <h2>Students List</h2>
                    <p>Students registered in the selected course.</p>
                </div>

                <span
                    class="doctor-students-list-count"
                    id="students-count"
                >
                    <?php echo $studentCount; ?>
                    <?php
                    echo $studentCount === 1
                        ? "Student"
                        : "Students";
                    ?>
                </span>

            </div>

            <div class="doctor-students-table-card">

                <div class="doctor-students-table-wrapper">

                    <table class="doctor-students-table">

                        <thead>
                            <tr>
                                <th>Student ID</th>
                                <th>Student Name</th>
                                <th>Major</th>
                                <th>Section</th>
                            </tr>
                        </thead>

                        <tbody id="students-table-body">

                            <?php if (!$course): ?>

                                <tr>
                                    <td
                                        colspan="4"
                                        class="doctor-students-empty"
                                    >
                                        Please select a valid course
                                        from My Courses.
                                    </td>
                                </tr>

                            <?php elseif (empty($students)): ?>

                                <tr>
                                    <td
                                        colspan="4"
                                        class="doctor-students-empty"
                                    >
                                        No students enrolled yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($students as $student): ?>

                                    <tr>
                                        <td>
                                            <span class="doctor-student-id">
                                                <?php
                                                echo escapeHtml(
                                                    $student["student_number"]
                                                );
                                                ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php
                                            echo escapeHtml(
                                                $student["full_name"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            Not specified
                                        </td>

                                        <td>
                                            <?php
                                            echo escapeHtml(
                                                $course["section_number"]
                                            );
                                            ?>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <a href="doctor-courses.php"
               class="back-courses-btn">
                ← Back to My Courses
            </a>

        </section>

    </main>

</body>
</html>
