
<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$studentId = (int)($_SESSION['user_id'] ?? 0);

/*
    GPA calculation:
    - Includes finalized grades only.
    - Failed courses count toward GPA attempted hours.
    - Passed courses count toward earned hours.
    - Pending courses are excluded.
*/

$stmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(c.credit_hours), 0) AS attempted_hours,
        COALESCE(
            SUM(c.credit_hours * g.grade_points),
            0
        ) AS total_quality_points,
        COALESCE(
            SUM(
                CASE
                    WHEN g.final_mark >= 60
                    THEN c.credit_hours
                    ELSE 0
                END
            ),
            0
        ) AS earned_hours
    FROM enrollments e
    INNER JOIN courses c
        ON c.id = e.course_id
    INNER JOIN grades g
        ON g.enrollment_id = e.id
    WHERE e.student_id = ?
");

$stmt->execute([$studentId]);
$record = $stmt->fetch(PDO::FETCH_ASSOC);

$attemptedHours = (int)($record['attempted_hours'] ?? 0);
$earnedHours = (int)($record['earned_hours'] ?? 0);
$totalQualityPoints = (float)(
    $record['total_quality_points'] ?? 0
);

$currentGPA = $attemptedHours > 0
    ? $totalQualityPoints / $attemptedHours
    : 0;

function gpaEscape($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>GPA Calculator - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .student-gpa-record-note {
            margin-top: 15px;
            color: #64748b;
            font-size: 14px;
            line-height: 1.7;
        }

        .student-gpa-record-summary {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 18px;
        }

        .student-gpa-record-item {
            background: #f1f5fb;
            border: 1px solid #dbe5f1;
            border-radius: 10px;
            padding: 12px 18px;
            color: #173b70;
        }

        .student-gpa-record-item strong {
            display: block;
            margin-top: 5px;
            font-size: 20px;
        }

        .student-gpa-field input[readonly] {
            background: #f1f5f9;
            color: #173b70;
            cursor: default;
        }

        .student-gpa-error {
            display: none;
            color: #b91c1c;
            margin-top: 15px;
            font-size: 14px;
        }
    </style>
</head>

<body class="gpa-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-gpa-main">

        <!-- Hero Section -->
        <section class="student-gpa-hero">

            <div class="student-gpa-hero-content">

                <span class="student-gpa-label">
                    STUDENT PORTAL
                </span>

                <h1>GPA Calculator</h1>

                <p>
                    Calculate your expected cumulative GPA
                    and explore how your upcoming courses
                    may affect your academic performance.
                </p>

            </div>

            <div class="student-gpa-hero-icon">
                🎓
            </div>

        </section>

        <section class="student-gpa-content">

            <div class="student-gpa-heading">

                <h2>Cumulative GPA Calculator</h2>

                <p>
                    Your current GPA is loaded automatically
                    from your academic record.
                    Add hypothetical courses to estimate
                    your future GPA.
                </p>

            </div>

            <!-- Current Academic Record -->
            <div class="student-gpa-card">

                <div class="student-gpa-card-heading">

                    <span class="student-gpa-step">01</span>

                    <div>
                        <h3>Current Academic Record</h3>

                        <p>
                            Your official academic information
                            from the university database.
                        </p>
                    </div>

                </div>

                <div class="student-gpa-input-grid">

                    <div class="student-gpa-field">

                        <label for="current-gpa">
                            Current GPA (out of 4.00)
                        </label>

                        <input
                            type="number"
                            id="current-gpa"
                            value="<?= number_format($currentGPA, 2, '.', '') ?>"
                            readonly
                        >

                    </div>

                    <div class="student-gpa-field">

                        <label for="completed-hours">
                            GPA Attempted Credit Hours
                        </label>

                        <input
                            type="number"
                            id="completed-hours"
                            value="<?= $attemptedHours ?>"
                            readonly
                        >

                    </div>

                </div>

                <!-- Exact values used for calculations -->
                <input
                    type="hidden"
                    id="current-quality-points"
                    value="<?= gpaEscape($totalQualityPoints) ?>"
                >

                <input
                    type="hidden"
                    id="current-attempted-hours"
                    value="<?= $attemptedHours ?>"
                >

                <div class="student-gpa-record-summary">

                    <div class="student-gpa-record-item">
                        Earned Credit Hours
                        <strong><?= $earnedHours ?></strong>
                    </div>

                    <div class="student-gpa-record-item">
                        GPA Attempted Hours
                        <strong><?= $attemptedHours ?></strong>
                    </div>

                </div>

                <p class="student-gpa-record-note">
                    Your current GPA includes finalized course
                    grades only. Failed courses count toward
                    GPA attempted hours, but not earned hours.
                    Pending grades are excluded.
                </p>

            </div>

            <!-- New Courses -->
            <div class="student-gpa-card">

                <div class="student-gpa-card-heading">

                    <span class="student-gpa-step">02</span>

                    <div>
                        <h3>Add New Courses</h3>

                        <p>
                            Add hypothetical courses, their
                            credit hours, and expected grade points.
                        </p>
                    </div>

                </div>

                <div class="student-gpa-table-wrapper">

                    <table class="student-gpa-table">

                        <thead>
                            <tr>
                                <th>Course Name</th>
                                <th>Credit Hours</th>
                                <th>Grade Points</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody id="courses-list">

                            <tr>

                                <td>
                                    <input
                                        type="text"
                                        placeholder="Course name"
                                        aria-label="Course name"
                                    >
                                </td>

                                <td>
                                    <input
                                        type="number"
                                        class="course-hours"
                                        min="1"
                                        step="1"
                                        value="3"
                                        aria-label="Credit hours"
                                    >
                                </td>

                                <td>
                                    <select
                                        class="course-grade"
                                        aria-label="Grade points"
                                    >
                                        <option value="4">4.00</option>
                                        <option value="3.75">3.75</option>
                                        <option value="3.5">3.50</option>
                                        <option value="3.25">3.25</option>
                                        <option value="3">3.00</option>
                                        <option value="2.75">2.75</option>
                                        <option value="2.5">2.50</option>
                                        <option value="2">2.00</option>
                                        <option value="1.75">1.75</option>
                                        <option value="1.5">1.50</option>
                                        <option value="1.25">1.25</option>
                                        <option value="1">1.00</option>
                                        <option value="0.75">0.75</option>
                                        <option value="0.5">0.50</option>
                                        <option value="0.25">0.25</option>
                                        <option value="0">0.00</option>
                                    </select>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="remove-course"
                                        onclick="removeCourse(this)"
                                    >
                                        Remove
                                    </button>
                                </td>

                            </tr>

                        </tbody>

                    </table>

                </div>

                <button
                    type="button"
                    class="add-course-btn"
                    onclick="addCourse()"
                >
                    + Add Course
                </button>

            </div>

            <!-- Calculate GPA -->
            <div class="student-gpa-card">

                <div class="student-gpa-card-heading">

                    <span class="student-gpa-step">03</span>

                    <div>
                        <h3>Calculate Your GPA</h3>

                        <p>
                            See your expected cumulative GPA
                            after adding the hypothetical courses.
                        </p>
                    </div>

                </div>

                <button
                    type="button"
                    class="calculate-btn"
                    onclick="calculateGPA()"
                >
                    Calculate GPA
                </button>

                <p
                    id="gpa-error"
                    class="student-gpa-error"
                    role="alert"
                ></p>

                <div class="gpa-result">

                    <span class="student-gpa-result-label">
                        Expected Cumulative GPA
                    </span>

                    <div class="student-gpa-result-number">

                        <span id="gpa-value">--</span>

                        <small>/ 4.00</small>

                    </div>

                    <p>
                        This result is an estimate only.
                        It does not change your official
                        grades or academic transcript.
                    </p>

                </div>

            </div>

        </section>

    </main>

    <script src="js/navbar.js"></script>
    <script src="js/gpa.js"></script>

</body>
</html>
