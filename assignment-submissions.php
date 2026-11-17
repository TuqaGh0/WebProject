
<?php
require_once __DIR__ . '/config/doctor-auth.php';
require_once __DIR__ . '/config/db.php';

$doctorId = (int)$_SESSION['user_id'];

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['grading_csrf'])) {
    $_SESSION['grading_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['grading_csrf'];

$assignmentId = filter_input(
    INPUT_GET,
    'assignment',
    FILTER_VALIDATE_INT
);

if (!$assignmentId) {
    http_response_code(400);
    exit('Please select an assignment from Manage Assignments.');
}

// Check assignment ownership
$assignmentStmt = $pdo->prepare("
    SELECT
        a.id,
        a.title,
        a.description,
        a.due_date,
        a.max_marks,
        cs.id AS section_id,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        c.course_code,
        c.course_name
    FROM assignments a
    INNER JOIN course_sections cs
        ON cs.id = a.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    WHERE a.id = ?
      AND cs.doctor_id = ?
");

$assignmentStmt->execute([
    $assignmentId,
    $doctorId
]);

$assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

if (!$assignment) {
    http_response_code(404);
    exit('Assignment not found or access denied.');
}

// Save grade and feedback
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $csrfToken,
            (string)($_POST['csrf_token'] ?? '')
        )) {
            throw new RuntimeException('Invalid request token.');
        }

        $submissionId = filter_var(
            $_POST['submission_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $gradeText = trim((string)($_POST['grade'] ?? ''));
        $feedback = trim((string)($_POST['feedback'] ?? ''));

        if (!$submissionId) {
            throw new RuntimeException('Invalid submission.');
        }

        if (
            $gradeText === '' ||
            !is_numeric($gradeText)
        ) {
            throw new RuntimeException('Please enter a valid grade.');
        }

        $grade = (float)$gradeText;
        $maxMarks = (float)$assignment['max_marks'];

        if (
            !is_finite($grade) ||
            $grade < 0 ||
            $grade > $maxMarks
        ) {
            throw new RuntimeException(
                'Grade must be between 0 and ' . $maxMarks . '.'
            );
        }

        if (strlen($feedback) > 2000) {
            throw new RuntimeException(
                'Feedback must not exceed 2000 characters.'
            );
        }

        $pdo->beginTransaction();

        // Only grade submissions for this doctor's assignment
        $checkStmt = $pdo->prepare("
            SELECT s.id
            FROM submissions s
            INNER JOIN assignments a
                ON a.id = s.assignment_id
            INNER JOIN course_sections cs
                ON cs.id = a.section_id
            WHERE s.id = ?
              AND a.id = ?
              AND cs.doctor_id = ?
            FOR UPDATE
        ");

        $checkStmt->execute([
            $submissionId,
            $assignmentId,
            $doctorId
        ]);

        if (!$checkStmt->fetchColumn()) {
            throw new RuntimeException(
                'Submission not found or access denied.'
            );
        }

        $updateStmt = $pdo->prepare("
            UPDATE submissions
            SET grade = ?, feedback = ?
            WHERE id = ?
        ");

        $updateStmt->execute([
            $grade,
            $feedback,
            $submissionId
        ]);

        $pdo->commit();

        $_SESSION['grading_notice'] = [
            'type' => 'success',
            'text' => 'Grade and feedback saved successfully!'
        ];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['grading_notice'] = [
            'type' => 'error',
            'text' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Could not save the grade.'
        ];

        if (!($e instanceof RuntimeException)) {
            error_log('Grading error: ' . $e->getMessage());
        }
    }

    header(
        'Location: assignment-submissions.php?assignment=' .
        $assignmentId,
        true,
        303
    );
    exit;
}

$notice = $_SESSION['grading_notice'] ?? null;
unset($_SESSION['grading_notice']);

// All students enrolled in this section
$studentsStmt = $pdo->prepare("
    SELECT
        u.id AS student_id,
        u.student_number,
        u.full_name,
        s.id AS submission_id,
        s.file_path,
        s.submitted_at,
        s.grade,
        s.feedback
    FROM enrollments e
    INNER JOIN users u
        ON u.id = e.student_id
    LEFT JOIN submissions s
        ON s.student_id = e.student_id
       AND s.assignment_id = ?
    WHERE e.section_id = ?
      AND u.role = 'student'
    ORDER BY u.full_name ASC
");

$studentsStmt->execute([
    $assignmentId,
    $assignment['section_id']
]);

$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

$submittedCount = 0;
$gradedCount = 0;

foreach ($students as $student) {
    if ($student['submission_id'] !== null) {
        $submittedCount++;

        if ($student['grade'] !== null) {
            $gradedCount++;
        }
    }
}

$totalStudents = count($students);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Assignment Submissions - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .grading-notice {
            margin: 20px 0;
            padding: 15px 20px;
            border-radius: 10px;
            font-weight: 600;
        }

        .grading-notice.success {
            background: #e7f7ee;
            color: #176438;
        }

        .grading-notice.error {
            background: #fff0f0;
            color: #a12323;
        }

        .submission-detail-extra {
            color: #64748b;
            font-size: 13px;
            margin-top: 7px;
            display: block;
        }

        .submissions-table-wrapper {
            overflow-x: auto;
        }

        .submissions-table {
            min-width: 1050px;
        }

        .submission-file-link {
            color: #2463b4;
            font-weight: 600;
            text-decoration: none;
        }

        .submission-file-link:hover {
            text-decoration: underline;
        }

        .grading-form {
            display: flex;
            flex-direction: column;
            gap: 8px;
            min-width: 190px;
        }

        .grading-form .grade-input {
            width: 110px;
            max-width: 100%;
        }

        .grading-feedback {
            width: 100%;
            min-height: 65px;
            padding: 9px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font: inherit;
            resize: vertical;
        }

        .grading-form .save-grade-btn {
            cursor: pointer;
            align-self: flex-start;
        }

        .grading-saved-label {
            color: #176438;
            font-size: 12px;
            font-weight: 600;
        }

        .grading-no-submission {
            color: #94a3b8;
        }

        .submissions-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 15px;
            color: #173b70;
            font-size: 14px;
            font-weight: 600;
        }

        .submissions-summary span {
            background: #edf3fb;
            border-radius: 8px;
            padding: 9px 13px;
        }

        .submissions-empty {
            text-align: center;
            padding: 30px;
            color: #64748b;
        }
    </style>
</head>

<body class="submissions-page">

    <!-- Doctor Navbar -->
    <header class="navbar doctor-dashboard-navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
            <a href="doctor-courses.php">My Courses</a>
            <a href="manage-course-offerings.php">Course Offerings</a>
            <a href="manage-assignments.php">Manage Assignments</a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
        </nav>

    </header>

    <main class="submissions-main">

        <!-- Page Header -->
        <section class="submissions-hero">

            <div class="submissions-hero-content">

                <span class="submissions-label">
                    FACULTY PORTAL
                </span>

                <h1>Assignment Submissions</h1>

                <p>
                    Review student submissions, track assignment
                    progress, and manage student grades.
                </p>

            </div>

            <div class="submissions-hero-icon">
                📄
            </div>

        </section>

        <?php if ($notice): ?>

            <div
                class="grading-notice <?= $notice['type'] === 'success'
                    ? 'success'
                    : 'error' ?>"
                role="status"
            >
                <?= h($notice['text']) ?>
            </div>

        <?php endif; ?>

        <!-- Assignment Details -->
        <section class="submissions-content">

            <div class="submissions-heading">

                <div>
                    <h2>Assignment Details</h2>
                    <p>Information about the selected assignment.</p>
                </div>

                <span class="submissions-info-badge">
                    Assignment Overview
                </span>

            </div>

            <div class="submission-details-card">

                <div class="submission-detail-item">

                    <span class="submission-detail-label">
                        Assignment
                    </span>

                    <strong>
                        <?= h($assignment['title']) ?>
                    </strong>

                </div>

                <div class="submission-detail-item">

                    <span class="submission-detail-label">
                        Course
                    </span>

                    <strong>
                        <?= h($assignment['course_name']) ?>
                    </strong>

                    <span class="submission-detail-extra">
                        <?= h($assignment['course_code']) ?>
                        — Section
                        <?= h($assignment['section_number']) ?>
                    </span>

                </div>

                <div class="submission-detail-item">

                    <span class="submission-detail-label">
                        Total Marks
                    </span>

                    <strong>
                        <?= h($assignment['max_marks']) ?>
                    </strong>

                </div>

                <div class="submission-detail-item">

                    <span class="submission-detail-label">
                        Due Date
                    </span>

                    <strong>
                        <?= h(
                            substr($assignment['due_date'], 0, 10)
                        ) ?>
                    </strong>

                </div>

            </div>

            <div class="submissions-summary">

                <span>
                    Enrolled Students:
                    <?= $totalStudents ?>
                </span>

                <span>
                    Submitted:
                    <?= $submittedCount ?>
                </span>

                <span>
                    Not Submitted:
                    <?= $totalStudents - $submittedCount ?>
                </span>

                <span>
                    Graded:
                    <?= $gradedCount ?>
                </span>

            </div>

        </section>

        <!-- Student Submissions -->
        <section class="submissions-list-section">

            <div class="submissions-heading">

                <div>
                    <h2>Student Submissions</h2>
                    <p>Review submitted work and assign grades.</p>
                </div>

                <span class="submissions-count">
                    <?= $submittedCount ?>
                    /
                    <?= $totalStudents ?>
                    Submitted
                </span>

            </div>

            <div class="submissions-table-card">

                <div class="submissions-table-wrapper">

                    <table class="submissions-table">

                        <thead>
                            <tr>
                                <th>Student ID</th>
                                <th>Student Name</th>
                                <th>Submission Date</th>
                                <th>Status</th>
                                <th>File</th>
                                <th>Grade</th>
                                <th>Action / Feedback</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$students): ?>

                                <tr>
                                    <td
                                        colspan="7"
                                        class="submissions-empty"
                                    >
                                        No students enrolled in this section.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($students as $student): ?>

                                    <?php
                                        $submitted =
                                            $student['submission_id'] !== null;

                                        $graded =
                                            $submitted &&
                                            $student['grade'] !== null;

                                        $formId =
                                            'grade-form-' .
                                            (int)$student['student_id'];
                                    ?>

                                    <tr>

                                        <td>
                                            <?= h(
                                                $student['student_number']
                                                ?: $student['student_id']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= h($student['full_name']) ?>
                                        </td>

                                        <td>
                                            <?= $submitted
                                                ? h($student['submitted_at'])
                                                : '—' ?>
                                        </td>

                                        <td>

                                            <?php if ($submitted): ?>

                                                <span class="status-submitted">
                                                    Submitted
                                                </span>

                                            <?php else: ?>

                                                <span class="status-pending">
                                                    Not Submitted
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?php if ($submitted): ?>

                                                <a
                                                    class="submission-file-link"
                                                    href="download-student-submission.php?id=<?= (int)$student['submission_id'] ?>"
                                                >
                                                    📎 Download File
                                                </a>

                                            <?php else: ?>

                                                <span class="grading-no-submission">
                                                    —
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?php if ($submitted): ?>

                                                <input
                                                    type="number"
                                                    class="grade-input"
                                                    name="grade"
                                                    form="<?= h($formId) ?>"
                                                    min="0"
                                                    max="<?= h($assignment['max_marks']) ?>"
                                                    step="0.01"
                                                    placeholder="Grade"
                                                    value="<?= $graded
                                                        ? h($student['grade'])
                                                        : '' ?>"
                                                    required
                                                >

                                                <span class="submission-detail-extra">
                                                    / <?= h($assignment['max_marks']) ?>
                                                </span>

                                                <?php if ($graded): ?>

                                                    <span class="grading-saved-label">
                                                        Graded
                                                    </span>

                                                <?php endif; ?>

                                            <?php else: ?>

                                                <span class="grading-no-submission">
                                                    —
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?php if ($submitted): ?>

                                                <form
                                                    id="<?= h($formId) ?>"
                                                    class="grading-form"
                                                    method="post"
                                                    action="assignment-submissions.php?assignment=<?= $assignmentId ?>"
                                                >

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= h($csrfToken) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="submission_id"
                                                        value="<?= (int)$student['submission_id'] ?>"
                                                    >

                                                    <textarea
                                                        name="feedback"
                                                        class="grading-feedback"
                                                        maxlength="2000"
                                                        placeholder="Feedback (optional)"
                                                    ><?= h($student['feedback'] ?? '') ?></textarea>

                                                    <button
                                                        type="submit"
                                                        class="save-grade-btn"
                                                    >
                                                        <?= $graded
                                                            ? 'Update Grade'
                                                            : 'Save Grade' ?>
                                                    </button>

                                                </form>

                                            <?php else: ?>

                                                <span class="grading-no-submission">
                                                    Waiting for submission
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

            <a
                href="manage-assignments.php"
                class="back-assignments-btn"
            >
                ← Back to Assignments
            </a>

        </section>

    </main>

</body>
</html>
