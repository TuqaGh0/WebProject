

<?php
require_once __DIR__ . "/config/student-auth.php";
require_once __DIR__ . "/config/db.php";

$studentId = (int) $_SESSION["user_id"];

// Get the student's registered classes

$stmt = $pdo->prepare("
    SELECT
        c.course_code,
        c.course_name,
        cs.section_number,
        sm.day_of_week,
        sm.start_time,
        sm.end_time,
        u.full_name AS instructor_name
    FROM enrollments e
    INNER JOIN course_sections cs
        ON e.section_id = cs.id
        AND e.course_id = cs.course_id
    INNER JOIN section_meetings sm
        ON sm.section_id = cs.id
    INNER JOIN courses c
        ON c.id = e.course_id
    LEFT JOIN users u
        ON u.id = cs.doctor_id
    WHERE e.student_id = ?
    ORDER BY sm.start_time, c.course_code
");


$stmt->execute([$studentId]);
$classes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Display database text safely
function h($value) {
    return htmlspecialchars(
        (string) ($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

// Format class times
function formatTime($time) {
    if (!$time) {
        return "--";
    }

    return date("g:i A", strtotime($time));
}

// Days of the week
$days = [
    "Sunday",
    "Monday",
    "Tuesday",
    "Wednesday",
    "Thursday"
];

// Automatic course colors
$courseColors = [
    ["#DBEAFE", "#2563EB"],
    ["#F3E8FF", "#9333EA"],
    ["#DCFCE7", "#16A34A"],
    ["#FEF3C7", "#D97706"],
    ["#FCE7F3", "#DB2777"],
    ["#CCFBF1", "#0D9488"],
    ["#FFEDD5", "#EA580C"],
    ["#E0E7FF", "#4F46E5"]
];

// Get a stable color for each course
function getCourseColor($courseCode, $colors) {

    $index = (int) (
        sprintf("%u", crc32($courseCode))
        % count($colors)
    );

    return $colors[$index];
}

// Organize classes by time and day
$schedule = [];
$timeSlots = [];

foreach ($classes as $class) {

    $day = $class["day_of_week"];
    $startTime = $class["start_time"];

    if (!in_array($day, $days, true)) {
        continue;
    }

    if (empty($startTime)) {
        continue;
    }

    $timeSlots[$startTime] = true;

    if (!isset($schedule[$startTime])) {
        $schedule[$startTime] = [];
    }

    if (!isset($schedule[$startTime][$day])) {
        $schedule[$startTime][$day] = [];
    }

    $schedule[$startTime][$day][] = $class;
}

// Sort class times
$timeSlots = array_keys($timeSlots);
sort($timeSlots);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Class Schedule - Smart University</title>

    <link rel="stylesheet" href="css/style.css">
</head>

<body class="schedule-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-schedule-main">

        <!-- Page Header -->
        <section class="student-schedule-hero">

            <div class="student-schedule-hero-content">

                <span class="student-schedule-label">
                    STUDENT PORTAL
                </span>

                <h1>Weekly Class Schedule</h1>

                <p>
                    Stay organized with your weekly lectures,
                    class times, and classroom locations.
                </p>

            </div>

            <div class="student-schedule-hero-icon">
                📅
            </div>

        </section>

        <!-- Weekly Schedule -->
        <section class="student-schedule-content">

            <div class="student-schedule-heading">

                <div>
                    <h2>My Weekly Timetable</h2>

                    <p>
                        View your scheduled classes from
                        Sunday to Thursday.
                    </p>
                </div>

                <span class="student-schedule-badge">
                    5 Days
                </span>

            </div>

            <div class="student-schedule-table-card">

                <div class="student-schedule-table-wrapper">

                    <table class="student-schedule-table">

                        <thead>
                            <tr>
                                <th scope="col">Time</th>

                                <?php foreach ($days as $day): ?>

                                    <th scope="col">
                                        <?php echo h($day); ?>
                                    </th>

                                <?php endforeach; ?>

                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($timeSlots)): ?>

                                <tr>
                                    <td
                                        colspan="6"
                                        class="student-schedule-empty"
                                        style="text-align: center; padding: 35px;"
                                    >
                                        No classes scheduled yet.
                                        Register for courses to view
                                        your weekly timetable.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($timeSlots as $time): ?>

                                    <tr>

                                        <th
                                            scope="row"
                                            class="student-schedule-time"
                                        >
                                            <?php
                                            echo h(formatTime($time));
                                            ?>
                                        </th>

                                        <?php foreach ($days as $day): ?>

                                            <td>

                                                <?php
                                                $dayClasses =
                                                    $schedule[$time][$day] ?? [];
                                                ?>

                                                <?php if (empty($dayClasses)): ?>

                                                    <span class="student-schedule-empty">
                                                        —
                                                    </span>

                                                <?php else: ?>

                                                    <?php foreach ($dayClasses as $class): ?>

                                                        <?php
                                                        // Assign color automatically
                                                        $colors = getCourseColor(
                                                            $class["course_code"],
                                                            $courseColors
                                                        );

                                                        $backgroundColor = $colors[0];
                                                        $borderColor = $colors[1];
                                                        ?>

                                                        <div
                                                            class="student-class-card"
                                                            style="
                                                                background-color: <?php echo $backgroundColor; ?>;
                                                                border-left: 5px solid <?php echo $borderColor; ?>;
                                                                border-radius: 10px;
                                                                padding: 14px;
                                                            "
                                                        >

                                                            <strong>
                                                                <?php
                                                                echo h(
                                                                    $class["course_name"]
                                                                );
                                                                ?>
                                                            </strong>

                                                            <span>
                                                                <?php
                                                                echo h(
                                                                    formatTime(
                                                                        $class["start_time"]
                                                                    )
                                                                );
                                                                ?>

                                                                -

                                                                <?php
                                                                echo h(
                                                                    formatTime(
                                                                        $class["end_time"]
                                                                    )
                                                                );
                                                                ?>
                                                            </span>

                                                            <span>
                                                                <?php
                                                                echo h(
                                                                    $class["course_code"]
                                                                );
                                                                ?>

                                                                -
                                                                Section

                                                                <?php
                                                                echo h(
                                                                    $class["section_number"]
                                                                );
                                                                ?>
                                                            </span>

                                                            <span class="student-class-room">
                                                                Room not assigned
                                                            </span>

                                                            <span>
                                                                <?php
                                                                echo !empty(
                                                                    $class["instructor_name"]
                                                                )
                                                                    ? h($class["instructor_name"])
                                                                    : "Instructor not assigned";
                                                                ?>
                                                            </span>

                                                        </div>

                                                    <?php endforeach; ?>

                                                <?php endif; ?>

                                            </td>

                                        <?php endforeach; ?>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

            <p class="student-schedule-note">
                Your timetable is updated automatically
                based on your registered courses.
            </p>

        </section>

    </main>

    <!-- Shared Student Navbar -->
    <script src="js/navbar.js"></script>

</body>
</html>
