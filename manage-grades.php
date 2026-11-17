
<?php
require_once __DIR__ . '/config/doctor-auth.php';
require_once __DIR__ . '/config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$doctorId = (int)($_SESSION['user_id'] ?? 0);

if (!isset($_SESSION['grades_csrf'])) {
    $_SESSION['grades_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['grades_csrf'];
$error = '';
$success = $_SESSION['grades_success'] ?? '';
unset($_SESSION['grades_success']);

function h($value) {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function validMark($value, $allowZero = true) {
    if (!is_scalar($value) || !is_numeric($value)) {
        return false;
    }

    $number = (float)$value;

    if (!is_finite($number) || $number > 100) {
        return false;
    }

    if ($allowZero ? $number < 0 : $number <= 0) {
        return false;
    }

    return preg_match(
        '/^\d{1,3}(\.\d{1,2})?$/',
        (string)$value
    ) === 1;
}

// Temporary grade scale.
// Replace with the official university scale when confirmed.
function calculateGrade($mark) {
    if ($mark >= 90) return ['A', 4.00];
    if ($mark >= 85) return ['A-', 3.75];
    if ($mark >= 80) return ['B+', 3.50];
    if ($mark >= 75) return ['B', 3.00];
    if ($mark >= 70) return ['B-', 2.75];
    if ($mark >= 65) return ['C+', 2.50];
    if ($mark >= 60) return ['C', 2.00];

    return ['F', 0.00];
}

function getComponents($pdo, $sectionId) {
    $stmt = $pdo->prepare("
        SELECT *
        FROM grade_components
        WHERE section_id = ?
        ORDER BY id
    ");

    $stmt->execute([$sectionId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getDistributionTotal($pdo, $sectionId) {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(max_marks), 0)
        FROM grade_components
        WHERE section_id = ?
    ");

    $stmt->execute([$sectionId]);

    return (float)$stmt->fetchColumn();
}

// Recalculate final grades when components or marks change.
function refreshFinalGrades($pdo, $sectionId) {
    $components = getComponents($pdo, $sectionId);
    $componentCount = count($components);

    $totalMax = 0;

    foreach ($components as $component) {
        $totalMax += (float)$component['max_marks'];
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM enrollments
        WHERE section_id = ?
    ");

    $stmt->execute([$sectionId]);
    $enrollments = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $statsStmt = $pdo->prepare("
        SELECT
            COUNT(DISTINCT scg.component_id) AS graded_count,
            COALESCE(SUM(scg.mark), 0) AS total_mark
        FROM student_component_grades scg
        INNER JOIN grade_components gc
            ON gc.id = scg.component_id
        WHERE scg.enrollment_id = ?
          AND gc.section_id = ?
    ");

    $saveStmt = $pdo->prepare("
        INSERT INTO grades
            (enrollment_id, final_mark, letter_grade, grade_points)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            final_mark = VALUES(final_mark),
            letter_grade = VALUES(letter_grade),
            grade_points = VALUES(grade_points)
    ");

    $deleteStmt = $pdo->prepare("
        DELETE FROM grades
        WHERE enrollment_id = ?
    ");

    foreach ($enrollments as $enrollmentId) {
        $enrollmentId = (int)$enrollmentId;

        $statsStmt->execute([$enrollmentId, $sectionId]);
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

        $gradedCount = (int)$stats['graded_count'];
        $totalMark = (float)$stats['total_mark'];

        $complete =
            $componentCount > 0 &&
            abs($totalMax - 100) < 0.001 &&
            $gradedCount === $componentCount;

        if ($complete) {
            [$letter, $points] = calculateGrade($totalMark);

            $saveStmt->execute([
                $enrollmentId,
                round($totalMark, 2),
                $letter,
                $points
            ]);
        } else {
            $deleteStmt->execute([$enrollmentId]);
        }
    }
}

// Get only sections belonging to this doctor.
$sectionsStmt = $pdo->prepare("
    SELECT
        cs.id,
        cs.section_number,
        c.course_code,
        c.course_name
    FROM course_sections cs
    INNER JOIN courses c
        ON c.id = cs.course_id
    WHERE cs.doctor_id = ?
    ORDER BY c.course_name, cs.section_number
");

$sectionsStmt->execute([$doctorId]);
$sections = $sectionsStmt->fetchAll(PDO::FETCH_ASSOC);

$allowedSections = array_map(
    'intval',
    array_column($sections, 'id')
);

$sectionId = (int)(
    $_POST['section_id']
    ?? $_GET['section_id']
    ?? ($allowedSections[0] ?? 0)
);

if ($sectionId && !in_array($sectionId, $allowedSections, true)) {
    http_response_code(403);
    exit('Access denied.');
}

// Handle gradebook actions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new Exception(
                'Invalid request. Please refresh the page.'
            );
        }

        if (!$sectionId) {
            throw new Exception('Please select a section.');
        }

        $action = $_POST['action'] ?? '';

        $pdo->beginTransaction();

        // Lock the section while changing its gradebook.
        $lockStmt = $pdo->prepare("
            SELECT id
            FROM course_sections
            WHERE id = ? AND doctor_id = ?
            FOR UPDATE
        ");

        $lockStmt->execute([$sectionId, $doctorId]);

        if (!$lockStmt->fetchColumn()) {
            throw new Exception(
                'You cannot manage this section.'
            );
        }

        if ($action === 'add_component') {

            $name = trim(
                (string)($_POST['component_name'] ?? '')
            );

            $max = $_POST['max_marks'] ?? '';

            if ($name === '' || strlen($name) > 100) {
                throw new Exception(
                    'Enter a valid component name.'
                );
            }

            if (!validMark($max, false)) {
                throw new Exception(
                    'Maximum marks must be between 0.01 and 100.'
                );
            }

            $newTotal =
                getDistributionTotal($pdo, $sectionId)
                + (float)$max;

            if ($newTotal > 100.001) {
                throw new Exception(
                    'Total distribution cannot exceed 100.'
                );
            }

            $stmt = $pdo->prepare("
                INSERT INTO grade_components
                    (section_id, component_name, max_marks, is_visible)
                VALUES (?, ?, ?, ?)
            ");

            $stmt->execute([
                $sectionId,
                $name,
                $max,
                isset($_POST['is_visible']) ? 1 : 0
            ]);

            refreshFinalGrades($pdo, $sectionId);

            $success = 'Grade component added successfully.';

        } elseif ($action === 'update_component') {

            $componentId = (int)(
                $_POST['component_id'] ?? 0
            );

            $name = trim(
                (string)($_POST['component_name'] ?? '')
            );

            $max = $_POST['max_marks'] ?? '';

            $stmt = $pdo->prepare("
                SELECT *
                FROM grade_components
                WHERE id = ? AND section_id = ?
            ");

            $stmt->execute([$componentId, $sectionId]);
            $component = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$component) {
                throw new Exception('Component not found.');
            }

            if ($name === '' || strlen($name) > 100) {
                throw new Exception(
                    'Enter a valid component name.'
                );
            }

            if (!validMark($max, false)) {
                throw new Exception(
                    'Enter valid maximum marks.'
                );
            }

            $newTotal =
                getDistributionTotal($pdo, $sectionId)
                - (float)$component['max_marks']
                + (float)$max;

            if ($newTotal > 100.001) {
                throw new Exception(
                    'Total distribution cannot exceed 100.'
                );
            }

            // Do not reduce a component maximum below
            // marks already given to students.
            $highestStmt = $pdo->prepare("
                SELECT MAX(scg.mark)
                FROM student_component_grades scg
                INNER JOIN enrollments e
                    ON e.id = scg.enrollment_id
                WHERE scg.component_id = ?
                  AND e.section_id = ?
            ");

            $highestStmt->execute([
                $componentId,
                $sectionId
            ]);

            $highestMark = $highestStmt->fetchColumn();

            if (
                $highestMark !== null &&
                (float)$highestMark > (float)$max + 0.001
            ) {
                throw new Exception(
                    'Some students have marks higher than the new maximum. '
                    . 'Edit their marks first.'
                );
            }

            $stmt = $pdo->prepare("
                UPDATE grade_components
                SET component_name = ?,
                    max_marks = ?,
                    is_visible = ?
                WHERE id = ? AND section_id = ?
            ");

            $stmt->execute([
                $name,
                $max,
                isset($_POST['is_visible']) ? 1 : 0,
                $componentId,
                $sectionId
            ]);

            refreshFinalGrades($pdo, $sectionId);

            $success = 'Component updated successfully.';

        } elseif ($action === 'delete_component') {

            $componentId = (int)(
                $_POST['component_id'] ?? 0
            );

            $stmt = $pdo->prepare("
                DELETE FROM grade_components
                WHERE id = ? AND section_id = ?
            ");

            $stmt->execute([
                $componentId,
                $sectionId
            ]);

            if ($stmt->rowCount() === 0) {
                throw new Exception('Component not found.');
            }

            // Related marks are deleted by FK cascade.
            refreshFinalGrades($pdo, $sectionId);

            $success = 'Component deleted successfully.';

        } elseif ($action === 'save_marks') {

            $componentId = (int)(
                $_POST['component_id'] ?? 0
            );

            $stmt = $pdo->prepare("
                SELECT max_marks
                FROM grade_components
                WHERE id = ? AND section_id = ?
            ");

            $stmt->execute([$componentId, $sectionId]);
            $maxMarks = $stmt->fetchColumn();

            if ($maxMarks === false) {
                throw new Exception('Component not found.');
            }

            $enrollStmt = $pdo->prepare("
                SELECT id
                FROM enrollments
                WHERE section_id = ?
            ");

            $enrollStmt->execute([$sectionId]);

            $allowedEnrollments = array_map(
                'intval',
                $enrollStmt->fetchAll(PDO::FETCH_COLUMN)
            );

            $marks = $_POST['marks'] ?? [];

            if (!is_array($marks)) {
                throw new Exception('Invalid marks data.');
            }

            $saveMarkStmt = $pdo->prepare("
                INSERT INTO student_component_grades
                    (enrollment_id, component_id, mark)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    mark = VALUES(mark)
            ");

            $deleteMarkStmt = $pdo->prepare("
                DELETE FROM student_component_grades
                WHERE enrollment_id = ? AND component_id = ?
            ");

            foreach ($marks as $enrollmentId => $mark) {

                $enrollmentId = filter_var(
                    $enrollmentId,
                    FILTER_VALIDATE_INT
                );

                if (
                    $enrollmentId === false ||
                    !in_array(
                        $enrollmentId,
                        $allowedEnrollments,
                        true
                    )
                ) {
                    throw new Exception(
                        'Invalid student enrollment.'
                    );
                }

                if (!is_scalar($mark)) {
                    throw new Exception(
                        'Invalid mark value.'
                    );
                }

                $mark = trim((string)$mark);

                // Empty field means no mark entered.
                if ($mark === '') {
                    $deleteMarkStmt->execute([
                        $enrollmentId,
                        $componentId
                    ]);

                    continue;
                }

                if (
                    !validMark($mark) ||
                    (float)$mark > (float)$maxMarks + 0.001
                ) {
                    throw new Exception(
                        'Marks must be between 0 and the component maximum.'
                    );
                }

                $saveMarkStmt->execute([
                    $enrollmentId,
                    $componentId,
                    $mark
                ]);
            }

            refreshFinalGrades($pdo, $sectionId);

            $success = 'Student marks saved successfully.';

        } else {
            throw new Exception('Unknown action.');
        }

        $pdo->commit();

        $_SESSION['grades_success'] = $success;

        header(
            'Location: manage-grades.php?section_id=' . $sectionId
        );
        exit;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof PDOException) {
            error_log($e->getMessage());
            $error = 'Database error. Please check the server log.';
        } else {
            $error = $e->getMessage();
        }
    }
}

// Load selected section data.
$components = [];
$students = [];
$existingMarks = [];
$finalGrades = [];
$distributionTotal = 0;

if ($sectionId) {

    $components = getComponents($pdo, $sectionId);

    $distributionTotal = getDistributionTotal(
        $pdo,
        $sectionId
    );

    $studentStmt = $pdo->prepare("
        SELECT
            e.id AS enrollment_id,
            u.full_name,
            u.student_number
        FROM enrollments e
        INNER JOIN users u
            ON u.id = e.student_id
        WHERE e.section_id = ?
        ORDER BY u.full_name
    ");

    $studentStmt->execute([$sectionId]);
    $students = $studentStmt->fetchAll(PDO::FETCH_ASSOC);

    $markStmt = $pdo->prepare("
        SELECT
            scg.enrollment_id,
            scg.component_id,
            scg.mark
        FROM student_component_grades scg
        INNER JOIN grade_components gc
            ON gc.id = scg.component_id
        INNER JOIN enrollments e
            ON e.id = scg.enrollment_id
        WHERE gc.section_id = ?
          AND e.section_id = ?
    ");

    $markStmt->execute([
        $sectionId,
        $sectionId
    ]);

    foreach (
        $markStmt->fetchAll(PDO::FETCH_ASSOC) as $row
    ) {
        $existingMarks
            [$row['component_id']]
            [$row['enrollment_id']] = $row['mark'];
    }

    $finalStmt = $pdo->prepare("
        SELECT
            g.enrollment_id,
            g.final_mark,
            g.letter_grade
        FROM grades g
        INNER JOIN enrollments e
            ON e.id = g.enrollment_id
        WHERE e.section_id = ?
    ");

    $finalStmt->execute([$sectionId]);

    foreach (
        $finalStmt->fetchAll(PDO::FETCH_ASSOC) as $row
    ) {
        $finalGrades[$row['enrollment_id']] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Manage Grades - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        /* Page layout */
        .grades-main {
            max-width: 1200px;
            margin: 35px auto;
            padding: 0 20px 60px;
        }

        /* Doctor navbar */
        .doctor-dashboard-navbar .nav-links {
            display: flex;
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
        }

        /* Hero section */
        .grades-hero {
            background: linear-gradient(
                135deg,
                #142d50,
                #2463b4
            );
            color: white;
            border-radius: 18px;
            padding: 35px;
            margin-bottom: 25px;
            text-align: center;
        }

        .grades-hero h1 {
            font-size: 30px;
            margin: 8px 0;
            color: #ffffff;
        }

        .grades-hero > span {
            color: #f5c76b;
            font-weight: 600;
            letter-spacing: 1.5px;
        }

        .grades-hero p {
            color: #e2e8f0;
            line-height: 1.7;
        }

        /* Content cards */
        .grades-card {
            background: white;
            border-radius: 14px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 5px 20px rgba(20,45,80,.08);
        }

        .grades-card h2 {
            color: #142d50;
            margin-bottom: 15px;
        }

        .grades-card h3 {
            color: #173b70;
            margin-bottom: 12px;
        }

        /* Forms */
        .grades-form-row {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
            margin-bottom: 15px;
        }

        .grades-input,
        .grades-select {
            padding: 11px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font: inherit;
            max-width: 100%;
        }

        .grades-input {
            width: 170px;
        }

        .grades-select {
            min-width: 250px;
        }

        /* Buttons */
        .grades-btn {
            background: #173b70;
            color: white;
            border: 0;
            border-radius: 8px;
            padding: 11px 18px;
            cursor: pointer;
            font: inherit;
        }

        .grades-btn:hover {
            background: #2463b4;
        }

        .grades-btn-danger {
            background: #b91c1c;
        }

        .grades-btn-danger:hover {
            background: #991b1b;
        }

        /* Messages */
        .grades-message {
            padding: 14px 18px;
            border-radius: 10px;
            margin-bottom: 20px;
        }

        .grades-success {
            background: #e8f7ee;
            color: #166534;
        }

        .grades-error {
            background: #fee2e2;
            color: #991b1b;
        }

        /* Tables */
        .grades-table-wrapper {
            overflow-x: auto;
        }

        .grades-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }

        .grades-table th,
        .grades-table td {
            padding: 13px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }

        .grades-table th {
            background: #f4f7fb;
            color: #173b70;
        }

        .grades-small-input {
            width: 95px;
            padding: 9px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
        }

        /* Grade components */
        .grades-component {
            border: 1px solid #e2e8f0;
            padding: 18px;
            border-radius: 12px;
            margin-top: 15px;
        }

        .grades-component h3 {
            color: #173b70;
            margin-bottom: 12px;
        }

        .grades-muted {
            color: #64748b;
            font-size: 14px;
            line-height: 1.7;
        }

        .grades-total {
            font-weight: bold;
            color: #173b70;
            margin: 15px 0;
        }

        .grades-warning {
            color: #b45309;
        }

        .grades-good {
            color: #15803d;
        }

        .grades-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 12px;
        }

        @media (max-width: 700px) {
            .grades-hero {
                padding: 25px;
            }

            .grades-card {
                padding: 16px;
            }

            .grades-select {
                min-width: 0;
                width: 100%;
            }
        }
    </style>
</head>

<body class="doctor-dashboard-page">

    <!-- Doctor Navbar -->
    <header class="navbar doctor-dashboard-navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">

            <a href="doctor-dashboard.php">
                Dashboard
            </a>

            <a href="doctor-courses.php">
                My Courses
            </a>

            <a href="manage-course-offerings.php">
                Course Offerings
            </a>

            <a href="manage-assignments.php">
                Manage Assignments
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

    <main class="grades-main">

        <!-- Hero Section -->
        <section class="grades-hero">

            <span>DOCTOR PORTAL</span>

            <h1>Manage Grades</h1>

            <p>
                Create grade components, enter student marks,
                and manage grade visibility.
            </p>

        </section>

        <!-- Success Message -->
        <?php if ($success): ?>

            <div class="grades-message grades-success">
                <?= h($success) ?>
            </div>

        <?php endif; ?>

        <!-- Error Message -->
        <?php if ($error): ?>

            <div class="grades-message grades-error">
                <?= h($error) ?>
            </div>

        <?php endif; ?>

        <!-- Select Section -->
        <section class="grades-card">

            <h2>Select Course Section</h2>

            <?php if (!$sections): ?>

                <p class="grades-muted">
                    No course sections assigned to your account.
                </p>

            <?php else: ?>

                <form method="GET">

                    <div class="grades-form-row">

                        <select
                            name="section_id"
                            class="grades-select"
                            required
                        >

                            <?php foreach ($sections as $section): ?>

                                <option
                                    value="<?= (int)$section['id'] ?>"
                                    <?= $sectionId === (int)$section['id']
                                        ? 'selected'
                                        : '' ?>
                                >
                                    <?= h($section['course_code']) ?>
                                    -
                                    <?= h($section['course_name']) ?>
                                    (Section <?= h($section['section_number']) ?>)
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <button
                            class="grades-btn"
                            type="submit"
                        >
                            Load Section
                        </button>

                    </div>

                </form>

            <?php endif; ?>

        </section>

        <?php if ($sectionId): ?>

            <!-- Grade Distribution -->
            <section class="grades-card">

                <h2>Grade Distribution</h2>

                <p class="grades-total">

                    Total:
                    <?= number_format($distributionTotal, 2) ?>
                    / 100

                    <?php if (abs($distributionTotal - 100) < 0.001): ?>

                        <span class="grades-good">
                            — Complete
                        </span>

                    <?php else: ?>

                        <span class="grades-warning">
                            — Incomplete
                        </span>

                    <?php endif; ?>

                </p>

                <p class="grades-muted">
                    Final grades are calculated only when the
                    distribution totals 100 and all student
                    component marks are entered.
                </p>

                <h3>Add Grade Component</h3>

                <form method="POST">

                    <input
                        type="hidden"
                        name="csrf"
                        value="<?= h($csrf) ?>"
                    >

                    <input
                        type="hidden"
                        name="section_id"
                        value="<?= $sectionId ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="add_component"
                    >

                    <div class="grades-form-row">

                        <input
                            type="text"
                            name="component_name"
                            class="grades-input"
                            placeholder="e.g. Midterm"
                            maxlength="100"
                            required
                        >

                        <input
                            type="number"
                            name="max_marks"
                            class="grades-input"
                            placeholder="Max marks"
                            min="0.01"
                            max="100"
                            step="0.01"
                            required
                        >

                        <label>
                            <input
                                type="checkbox"
                                name="is_visible"
                                value="1"
                            >
                            Show to students
                        </label>

                        <button
                            class="grades-btn"
                            type="submit"
                        >
                            Add Component
                        </button>

                    </div>

                </form>

                <!-- Existing Components -->
                <?php foreach ($components as $component): ?>

                    <div class="grades-component">

                        <form method="POST">

                            <input
                                type="hidden"
                                name="csrf"
                                value="<?= h($csrf) ?>"
                            >

                            <input
                                type="hidden"
                                name="section_id"
                                value="<?= $sectionId ?>"
                            >

                            <input
                                type="hidden"
                                name="component_id"
                                value="<?= (int)$component['id'] ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="update_component"
                            >

                            <div class="grades-form-row">

                                <input
                                    type="text"
                                    name="component_name"
                                    class="grades-input"
                                    value="<?= h($component['component_name']) ?>"
                                    maxlength="100"
                                    required
                                >

                                <input
                                    type="number"
                                    name="max_marks"
                                    class="grades-input"
                                    value="<?= h($component['max_marks']) ?>"
                                    min="0.01"
                                    max="100"
                                    step="0.01"
                                    required
                                >

                                <label>

                                    <input
                                        type="checkbox"
                                        name="is_visible"
                                        value="1"
                                        <?= $component['is_visible']
                                            ? 'checked'
                                            : '' ?>
                                    >

                                    Show to students

                                </label>

                                <button
                                    class="grades-btn"
                                    type="submit"
                                >
                                    Save Changes
                                </button>

                            </div>

                        </form>

                        <form
                            method="POST"
                            onsubmit="return confirm('Delete this component and all its student marks?');"
                        >

                            <input
                                type="hidden"
                                name="csrf"
                                value="<?= h($csrf) ?>"
                            >

                            <input
                                type="hidden"
                                name="section_id"
                                value="<?= $sectionId ?>"
                            >

                            <input
                                type="hidden"
                                name="component_id"
                                value="<?= (int)$component['id'] ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="delete_component"
                            >

                            <button
                                class="grades-btn grades-btn-danger"
                                type="submit"
                            >
                                Delete Component
                            </button>

                        </form>

                    </div>

                <?php endforeach; ?>

            </section>

            <!-- Enter Student Marks -->
            <section class="grades-card">

                <h2>Enter Student Marks</h2>

                <?php if (!$components): ?>

                    <p class="grades-muted">
                        Add grade components first.
                    </p>

                <?php elseif (!$students): ?>

                    <p class="grades-muted">
                        No students enrolled in this section.
                    </p>

                <?php else: ?>

                    <?php foreach ($components as $component): ?>

                        <div class="grades-component">

                            <h3>
                                <?= h($component['component_name']) ?>
                                (<?= h($component['max_marks']) ?> marks)
                            </h3>

                            <p class="grades-muted">

                                Visibility:
                                <?= $component['is_visible']
                                    ? 'Visible'
                                    : 'Hidden' ?>

                            </p>

                            <form method="POST">

                                <input
                                    type="hidden"
                                    name="csrf"
                                    value="<?= h($csrf) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="section_id"
                                    value="<?= $sectionId ?>"
                                >

                                <input
                                    type="hidden"
                                    name="component_id"
                                    value="<?= (int)$component['id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="save_marks"
                                >

                                <div class="grades-table-wrapper">

                                    <table class="grades-table">

                                        <thead>
                                            <tr>
                                                <th>Student</th>
                                                <th>Student Number</th>
                                                <th>Mark</th>
                                            </tr>
                                        </thead>

                                        <tbody>

                                            <?php foreach ($students as $student): ?>

                                                <?php
                                                    $enrollmentId =
                                                        (int)$student['enrollment_id'];

                                                    $currentMark =
                                                        $existingMarks[$component['id']][$enrollmentId]
                                                        ?? '';
                                                ?>

                                                <tr>

                                                    <td>
                                                        <?= h($student['full_name']) ?>
                                                    </td>

                                                    <td>
                                                        <?= h($student['student_number']) ?>
                                                    </td>

                                                    <td>

                                                        <input
                                                            type="number"
                                                            class="grades-small-input"
                                                            name="marks[<?= $enrollmentId ?>]"
                                                            value="<?= h($currentMark) ?>"
                                                            min="0"
                                                            max="<?= h($component['max_marks']) ?>"
                                                            step="0.01"
                                                        >

                                                        /
                                                        <?= h($component['max_marks']) ?>

                                                    </td>

                                                </tr>

                                            <?php endforeach; ?>

                                        </tbody>

                                    </table>

                                </div>

                                <div class="grades-actions">

                                    <button
                                        class="grades-btn"
                                        type="submit"
                                    >
                                        Save Marks
                                    </button>

                                </div>

                            </form>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </section>

            <!-- Final Grade Summary -->
            <section class="grades-card">

                <h2>Final Grade Summary</h2>

                <p class="grades-muted">
                    Final grades are saved automatically after
                    all required marks are complete.
                    Passing mark: 60/100.
                </p>

                <?php if (!$students): ?>

                    <p class="grades-muted">
                        No enrolled students.
                    </p>

                <?php else: ?>

                    <div class="grades-table-wrapper">

                        <table class="grades-table">

                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Final Mark</th>
                                    <th>Letter Grade</th>
                                    <th>Result</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($students as $student): ?>

                                    <?php
                                        $enrollmentId =
                                            (int)$student['enrollment_id'];

                                        $final =
                                            $finalGrades[$enrollmentId]
                                            ?? null;
                                    ?>

                                    <tr>

                                        <td>
                                            <?= h($student['full_name']) ?>
                                        </td>

                                        <td>
                                            <?= $final
                                                ? h($final['final_mark'])
                                                : 'Pending' ?>
                                        </td>

                                        <td>
                                            <?= $final
                                                ? h($final['letter_grade'])
                                                : '—' ?>
                                        </td>

                                        <td>

                                            <?php if (!$final): ?>

                                                Pending

                                            <?php elseif ((float)$final['final_mark'] >= 60): ?>

                                                <span class="grades-good">
                                                    Pass
                                                </span>

                                            <?php else: ?>

                                                <span class="grades-warning">
                                                    Fail
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php endif; ?>

            </section>

        <?php endif; ?>

    </main>

</body>
</html>

