
<?php
require_once __DIR__ . "/config/student-auth.php";
require_once __DIR__ . "/config/db.php";

// Get the logged-in student ID
$studentId = (int) $_SESSION["user_id"];

// Get registered courses from the database
$stmt = $pdo->prepare("
    SELECT
        c.course_code,
        c.course_name,
        c.credit_hours,
        u.full_name AS instructor_name
    FROM enrollments e
    INNER JOIN courses c
        ON e.course_id = c.id
    INNER JOIN course_sections cs
        ON e.section_id = cs.id
        AND cs.course_id = c.id
    LEFT JOIN users u
        ON cs.doctor_id = u.id
    WHERE e.student_id = ?
    ORDER BY c.course_code
");

$stmt->execute([$studentId]);

$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count registered courses
$courseCount = count($courses);

// Function to display text safely
function h($value) {
    return htmlspecialchars(
        (string) ($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>My Courses - Smart University</title>

    <link rel="stylesheet" href="css/style.css">
</head>

<body class="courses-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-courses-main">

        <!-- Page Header -->
        <section class="student-courses-hero">

            <div class="student-courses-hero-content">

                <span class="student-courses-label">
                    STUDENT PORTAL
                </span>

                <h1>My Courses</h1>

                <p>
                    Explore your registered courses,
                    view course details, and stay organized
                    throughout your academic journey.
                </p>

            </div>

            <div class="student-courses-hero-icon">
                📚
            </div>

        </section>

        <!-- Registered Courses -->
        <section class="student-courses-content">

            <div class="student-courses-heading">

                <div>
                    <h2>Registered Courses</h2>

                    <p>
                        View the courses you are currently
                        enrolled in.
                    </p>
                </div>

                <span class="student-courses-count">
                    <?php echo $courseCount; ?>

                    <?php
                    echo $courseCount === 1
                        ? "Course"
                        : "Courses";
                    ?>
                </span>

            </div>

            <div class="student-courses-table-card">

                <div class="student-courses-table-wrapper">

                    <table class="student-courses-table">

                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th>Credit Hours</th>
                                <th>Instructor</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($courses)): ?>

                                <tr>
                                    <td
                                        colspan="4"
                                        style="text-align: center; padding: 30px;"
                                    >
                                        No registered courses yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($courses as $course): ?>

                                    <tr>

                                        <td>
                                            <span class="student-course-code">
                                                <?php
                                                echo h(
                                                    $course["course_code"]
                                                );
                                                ?>
                                            </span>
                                        </td>

                                        <td class="student-course-name">
                                            <?php
                                            echo h(
                                                $course["course_name"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <span class="student-course-credits">
                                                <?php
                                                echo (int) $course["credit_hours"];
                                                ?>
                                                Credits
                                            </span>
                                        </td>

                                        <td>
                                            <?php
                                            if (!empty($course["instructor_name"])) {
                                                echo h(
                                                    $course["instructor_name"]
                                                );
                                            } else {
                                                echo "Not assigned";
                                            }
                                            ?>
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

    <!-- Shared Student Navbar -->
    <script src="js/navbar.js"></script>

</body>
</html>
