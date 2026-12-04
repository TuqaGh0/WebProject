<?php
require_once __DIR__ . "/config/student-auth.php";
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
</head>

<body class="dashboard-page">

    <!-- Shared Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-dashboard">

        <!-- Welcome Section -->
        <section class="student-welcome">

            <div class="student-welcome-content">

                <span class="student-welcome-label">
                    STUDENT PORTAL
                </span>

                <h1>Welcome to Your Dashboard!</h1>

                <p>
                    Everything you need for your academic journey,
                    organized in one place.
                </p>

            </div>

            <div class="student-welcome-decoration">
                🎓
            </div>

        </section>

        <!-- Academic Services -->
        <section class="student-dashboard-services">

            <div class="student-dashboard-heading">

                <div>
                    <h2>Academic Services</h2>
                    <p>Quick access to your university tools.</p>
                </div>

                <span class="student-services-count">
                    10 Services
                </span>

            </div>

            <div class="student-dashboard-grid">

                <a href="academic-advisor.php" class="student-dashboard-card">
                    <div class="student-card-icon student-icon-blue" aria-hidden="true">&#128172;</div>
                    <h3>Academic Advisor</h3>
                    <p>Ask Daleel about academic policies and the Computer Engineering study plan.</p>
                    <span class="student-card-arrow" aria-hidden="true">&rarr;</span>
                </a>

                <!-- My Courses -->
                <a href="courses.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-blue">
                        📚
                    </div>

                    <h3>My Courses</h3>

                    <p>
                        View your registered courses
                        and academic information.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Class Schedule -->
                <a href="schedule.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-pink">
                        📅
                    </div>

                    <h3>Class Schedule</h3>

                    <p>
                        Organize your weekly lectures
                        and class times.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Assignments & Exams -->
                <a href="assignments.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-green">
                        📋
                    </div>

                    <h3>Assignments & Exams</h3>

                    <p>
                        Track assignments, upcoming
                        exams, and deadlines.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- My Grades -->
                <a href="my-grades.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-blue">
                        📊
                    </div>

                    <h3>My Grades</h3>

                    <p>
                        View published marks,
                        course grades, and results.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- My Study Plan -->
                <a href="study-plan.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-green">
                        🎓
                    </div>

                    <h3>My Study Plan</h3>

                    <p>
                        Explore your study plan,
                        completed courses, and
                        academic progress.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- GPA Calculator -->
                <a href="gpa.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-purple">
                        🧮
                    </div>

                    <h3>GPA Calculator</h3>

                    <p>
                        Calculate your GPA and
                        monitor academic progress.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Academic Transcript -->
                <a href="transcript.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-orange">
                        📄
                    </div>

                    <h3>Academic Transcript</h3>

                    <p>
                        Review your grades and
                        academic records.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Course Registration -->
                <a href="registration.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-teal">
                        📝
                    </div>

                    <h3>Course Registration</h3>

                    <p>
                        Browse available courses
                        and manage registration.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- My Attendance -->
                <a href="my-attendance.php" class="student-dashboard-card">

                    <div class="student-card-icon student-icon-yellow">
                        ✅
                    </div>

                    <h3>My Attendance</h3>

                    <p>
                        Check your attendance
                        records and absences.
                    </p>

                    <span class="student-card-arrow">
                        Explore →
                    </span>

                </a>

            </div>

        </section>

    </main>

    <!-- Shared Student Navbar JavaScript -->
    <script src="js/navbar.js"></script>

</body>
</html>