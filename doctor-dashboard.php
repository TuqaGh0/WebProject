
<?php
require_once __DIR__ . "/config/doctor-auth.php";
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Doctor Dashboard - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        /* Teaching service cards */
        .doctor-services-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px;
        }

        /* Course Offerings icon */
        .doctor-icon-orange {
            background: #fff0df;
            color: #b86b18;
        }

        /* Manage Grades icon */
        .doctor-icon-teal {
            background: #e1f5f3;
            color: #137c78;
        }

        @media (max-width: 1100px) {
            .doctor-services-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .doctor-services-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>

</head>

<body class="doctor-dashboard-page">

    <!-- Doctor Navigation Bar -->
    <header class="navbar doctor-dashboard-navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">

            <a href="doctor-courses.php">
                My Courses
            </a>

            <a href="manage-assignments.php">
                Manage Assignments
            </a>

            <a href="manage-grades.php">
                Manage Grades
            </a>

            <a href="attendance.php">
                Attendance
            </a>

            <a href="index.html">
                Home
            </a>

            <a href="api/logout.php">
                Logout
            </a>

        </nav>

    </header>

    <main class="doctor-dashboard-main">

        <!-- Welcome Section -->
        <section class="doctor-welcome">

            <div class="doctor-welcome-content">

                <span class="doctor-welcome-label">
                    FACULTY PORTAL
                </span>

                <h1>
                    Welcome to Your Teaching Dashboard!
                </h1>

                <p>
                    Manage your courses, sections, assignments,
                    grades, and student attendance — all in one place.
                </p>

            </div>

            <div class="doctor-welcome-decoration">
                👨‍🏫
            </div>

        </section>

        <!-- Teaching Services -->
        <section class="doctor-services">

            <div class="doctor-services-heading">

                <div>

                    <h2>Teaching Services</h2>

                    <p>
                        Quick access to your academic management tools.
                    </p>

                </div>

                <span class="doctor-services-count">
                    5 Services
                </span>

            </div>

            <div class="doctor-services-grid">

                <!-- My Courses -->
                <a href="doctor-courses.php"
                   class="doctor-service-card">

                    <div class="doctor-card-icon doctor-icon-blue">
                        📚
                    </div>

                    <h3>My Courses</h3>

                    <p>
                        View your assigned courses
                        and enrolled students.
                    </p>

                    <span class="doctor-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Manage Course Offerings -->
                <a href="manage-course-offerings.php"
                   class="doctor-service-card">

                    <div class="doctor-card-icon doctor-icon-orange">
                        🗓️
                    </div>

                    <h3>Manage Course Offerings</h3>

                    <p>
                        Create course sections, set weekly
                        schedules, and manage section cancellations.
                    </p>

                    <span class="doctor-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Manage Assignments -->
                <a href="manage-assignments.php"
                   class="doctor-service-card">

                    <div class="doctor-card-icon doctor-icon-purple">
                        📝
                    </div>

                    <h3>Manage Assignments</h3>

                    <p>
                        Create assignments, review
                        submissions, and manage grading.
                    </p>

                    <span class="doctor-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Manage Grades -->
                <a href="manage-grades.php"
                   class="doctor-service-card">

                    <div class="doctor-card-icon doctor-icon-teal">
                        📊
                    </div>

                    <h3>Manage Grades</h3>

                    <p>
                        Set grading components, enter student
                        marks, and control grade visibility.
                    </p>

                    <span class="doctor-card-arrow">
                        Explore →
                    </span>

                </a>

                <!-- Attendance Management -->
                <a href="attendance.php"
                   class="doctor-service-card">

                    <div class="doctor-card-icon doctor-icon-green">
                        📋
                    </div>

                    <h3>Attendance Management</h3>

                    <p>
                        Record student attendance
                        and manage absence records.
                    </p>

                    <span class="doctor-card-arrow">
                        Explore →
                    </span>

                </a>

            </div>

        </section>

    </main>

</body>
</html>


