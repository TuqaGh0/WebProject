
<?php
require_once __DIR__ . '/config/doctor-auth.php';
require_once __DIR__ . '/config/db.php';

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function validateAttachment(array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }

    if ($file['error'] !== UPLOAD_ERR_OK ||
        !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException(
            'File upload failed. Check PHP upload limits.'
        );
    }

    if ($file['size'] < 1 || $file['size'] > 20 * 1024 * 1024) {
        throw new RuntimeException(
            'File must be 20 MB or smaller.'
        );
    }

    $original = basename(
        str_replace('\\', '/', (string)$file['name'])
    );

    $extension = strtolower(
        pathinfo($original, PATHINFO_EXTENSION)
    );

    $allowedExtensions = [
        'pdf', 'doc', 'docx', 'ppt', 'pptx'
    ];

    if (!in_array($extension, $allowedExtensions, true)) {
        throw new RuntimeException(
            'Only PDF, Word and PowerPoint files are allowed.'
        );
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))
        ->file($file['tmp_name']);

    if ($extension === 'pdf') {

        $handle = fopen($file['tmp_name'], 'rb');
        $header = fread($handle, 5);
        fclose($handle);

        if ($header !== '%PDF-' || $mime !== 'application/pdf') {
            throw new RuntimeException('Invalid PDF file.');
        }

    } elseif (in_array($extension, ['docx', 'pptx'], true)) {

        $allowedMime = [
            'application/zip',
            'application/octet-stream',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation'
        ];

        if (!in_array($mime, $allowedMime, true)) {
            throw new RuntimeException('Invalid Office file.');
        }

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException(
                'Enable the PHP zip extension to upload modern Office files.'
            );
        }

        $zip = new ZipArchive();

        if ($zip->open($file['tmp_name']) !== true) {
            throw new RuntimeException('Invalid Office document.');
        }

        $required = $extension === 'docx'
            ? 'word/document.xml'
            : 'ppt/presentation.xml';

        $valid =
            $zip->locateName('[Content_Types].xml') !== false &&
            $zip->locateName($required) !== false;

        $zip->close();

        if (!$valid) {
            throw new RuntimeException(
                'The file does not match its extension.'
            );
        }

    } else {

        $handle = fopen($file['tmp_name'], 'rb');
        $signature = fread($handle, 8);
        fclose($handle);

        $validMime = [
            'application/x-ole-storage',
            'application/vnd.ms-powerpoint',
            'application/msword',
            'application/octet-stream',
            'application/CDFV2',
            'application/vnd.ms-office'
        ];

        if (
            $signature !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" ||
            !in_array($mime, $validMime, true)
        ) {
            throw new RuntimeException(
                'Invalid legacy Office file.'
            );
        }
    }

    return [$original, $extension];
}

$doctorId = (int)$_SESSION['user_id'];

if (empty($_SESSION['assignments_csrf'])) {
    $_SESSION['assignments_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['assignments_csrf'];

$storage = __DIR__ . '/uploads/assignment-files';

// Doctor's teaching sections
$sectionsStmt = $pdo->prepare("
    SELECT
        cs.id,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        c.course_code,
        c.course_name
    FROM course_sections cs
    INNER JOIN courses c ON c.id = cs.course_id
    WHERE cs.doctor_id = ?
    ORDER BY
        cs.academic_year DESC,
        cs.semester,
        c.course_code,
        cs.section_number
");

$sectionsStmt->execute([$doctorId]);

$sections = $sectionsStmt->fetchAll(PDO::FETCH_ASSOC);

$allowedSectionIds = array_map(
    'intval',
    array_column($sections, 'id')
);

// Handle create, update and delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $csrfToken,
        (string)($_POST['csrf_token'] ?? '')
    )) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $action = (string)($_POST['action'] ?? '');

    $newFilePath = null;
    $oldFileToRemove = null;

    try {

        if ($action === 'create' || $action === 'update') {

            $sectionId = filter_var(
                $_POST['section_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $assignmentId = filter_var(
                $_POST['assignment_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $title = trim((string)($_POST['title'] ?? ''));

            $description = trim(
                (string)($_POST['description'] ?? '')
            );

            $dueDate = (string)($_POST['due_date'] ?? '');

            $marks = filter_var(
                $_POST['max_marks'] ?? null,
                FILTER_VALIDATE_INT
            );

            $date = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $dueDate
            );

            if (
                !$sectionId ||
                !in_array((int)$sectionId, $allowedSectionIds, true)
            ) {
                throw new RuntimeException(
                    'Choose one of your teaching sections.'
                );
            }

            if (
                $title === '' ||
                strlen($title) > 255 ||
                $description === ''
            ) {
                throw new RuntimeException(
                    'Enter a title and description.'
                );
            }

            if (!$date || $date->format('Y-m-d') !== $dueDate) {
                throw new RuntimeException(
                    'Enter a valid due date.'
                );
            }

            if (!$marks || $marks < 1 || $marks > 1000) {
                throw new RuntimeException(
                    'Total marks must be between 1 and 1000.'
                );
            }

            $file = $_FILES['attachment'] ?? [
                'error' => UPLOAD_ERR_NO_FILE
            ];

            [$original, $extension] = validateAttachment($file);

            $pdo->beginTransaction();

            $previous = null;

            if ($action === 'update') {

                if (!$assignmentId) {
                    throw new RuntimeException(
                        'Invalid assignment ID.'
                    );
                }

                $checkStmt = $pdo->prepare("
                    SELECT
                        a.id,
                        a.section_id,
                        a.max_marks,
                        a.attachment_path
                    FROM assignments a
                    INNER JOIN course_sections cs
                        ON cs.id = a.section_id
                    WHERE a.id = ?
                      AND cs.doctor_id = ?
                    FOR UPDATE
                ");

                $checkStmt->execute([
                    $assignmentId,
                    $doctorId
                ]);

                $previous = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$previous) {
                    throw new RuntimeException(
                        'Assignment not found.'
                    );
                }

                $countStmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM submissions
                    WHERE assignment_id = ?
                ");

                $countStmt->execute([$assignmentId]);

                $submissionCount = (int)$countStmt->fetchColumn();

                if (
                    $submissionCount > 0 &&
                    (
                        (int)$previous['section_id'] !== (int)$sectionId ||
                        (float)$previous['max_marks'] !== (float)$marks
                    )
                ) {
                    throw new RuntimeException(
                        'Section and marks cannot change after submissions.'
                    );
                }
            }

            // Save new attachment
            if ($original !== null) {

                if (
                    !is_dir($storage) &&
                    !mkdir($storage, 0750, true) &&
                    !is_dir($storage)
                ) {
                    throw new RuntimeException(
                        'Could not create upload directory.'
                    );
                }

                // Prevent direct access to uploaded files
                $denyFile = $storage . '/.htaccess';

                if (
                    !file_exists($denyFile) &&
                    file_put_contents(
                        $denyFile,
                        "Require all denied\nDeny from all\n"
                    ) === false
                ) {
                    throw new RuntimeException(
                        'Could not secure upload directory.'
                    );
                }

                $newFilePath =
                    bin2hex(random_bytes(20)) . '.' . $extension;

                if (!move_uploaded_file(
                    $file['tmp_name'],
                    $storage . '/' . $newFilePath
                )) {
                    throw new RuntimeException(
                        'Could not save the uploaded file.'
                    );
                }
            }

            // Create assignment
            if ($action === 'create') {

                $insertStmt = $pdo->prepare("
                    INSERT INTO assignments
                    (
                        section_id,
                        title,
                        description,
                        due_date,
                        max_marks,
                        attachment_path
                    )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                $insertStmt->execute([
                    $sectionId,
                    $title,
                    $description,
                    $dueDate,
                    $marks,
                    $newFilePath
                ]);

                $message = 'Assignment created successfully!';

            } else {

                // Update assignment
                $removeAttachment =
                    isset($_POST['remove_attachment']) &&
                    $_POST['remove_attachment'] === '1';

                $attachmentPath = $newFilePath ??
                    (
                        $removeAttachment
                            ? null
                            : $previous['attachment_path']
                    );

                $updateStmt = $pdo->prepare("
                    UPDATE assignments
                    SET
                        section_id = ?,
                        title = ?,
                        description = ?,
                        due_date = ?,
                        max_marks = ?,
                        attachment_path = ?
                    WHERE id = ?
                ");

                $updateStmt->execute([
                    $sectionId,
                    $title,
                    $description,
                    $dueDate,
                    $marks,
                    $attachmentPath,
                    $assignmentId
                ]);

                if (
                    ($newFilePath !== null || $removeAttachment) &&
                    $previous['attachment_path']
                ) {
                    $oldFileToRemove =
                        $previous['attachment_path'];
                }

                $message = 'Assignment updated successfully!';
            }

            $pdo->commit();

            // Remove replaced attachment after saving changes
            if (
                $oldFileToRemove &&
                preg_match(
                    '/^[a-f0-9]{40}\.(pdf|doc|docx|ppt|pptx)$/',
                    $oldFileToRemove
                )
            ) {
                @unlink($storage . '/' . $oldFileToRemove);
            }

        } elseif ($action === 'delete') {

            $assignmentId = filter_var(
                $_POST['assignment_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$assignmentId) {
                throw new RuntimeException(
                    'Invalid assignment ID.'
                );
            }

            $pdo->beginTransaction();

            $checkStmt = $pdo->prepare("
                SELECT a.attachment_path
                FROM assignments a
                INNER JOIN course_sections cs
                    ON cs.id = a.section_id
                WHERE a.id = ?
                  AND cs.doctor_id = ?
                FOR UPDATE
            ");

            $checkStmt->execute([
                $assignmentId,
                $doctorId
            ]);

            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                throw new RuntimeException(
                    'Assignment not found.'
                );
            }

            $countStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM submissions
                WHERE assignment_id = ?
            ");

            $countStmt->execute([$assignmentId]);

            if ((int)$countStmt->fetchColumn() > 0) {
                throw new RuntimeException(
                    'Cannot delete an assignment with submissions.'
                );
            }

            $deleteStmt = $pdo->prepare("
                DELETE FROM assignments
                WHERE id = ?
            ");

            $deleteStmt->execute([$assignmentId]);

            $pdo->commit();

            if (
                $existing['attachment_path'] &&
                preg_match(
                    '/^[a-f0-9]{40}\.(pdf|doc|docx|ppt|pptx)$/',
                    $existing['attachment_path']
                )
            ) {
                @unlink(
                    $storage . '/' . $existing['attachment_path']
                );
            }

            $message = 'Assignment deleted successfully!';

        } else {
            throw new RuntimeException('Invalid action.');
        }

        $_SESSION['assignments_notice'] = [
            'type' => 'success',
            'text' => $message
        ];

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (
            $newFilePath &&
            is_file($storage . '/' . $newFilePath)
        ) {
            @unlink($storage . '/' . $newFilePath);
        }

        if ($e instanceof RuntimeException) {
            $error = $e->getMessage();
        } else {
            error_log(
                'Assignment upload error: ' . $e->getMessage()
            );

            $error = 'Could not save the assignment.';
        }

        $_SESSION['assignments_notice'] = [
            'type' => 'error',
            'text' => $error
        ];
    }

    header('Location: manage-assignments.php', true, 303);
    exit;
}

// Show feedback message
$notice = $_SESSION['assignments_notice'] ?? null;
unset($_SESSION['assignments_notice']);

// Load assignment for editing
$editing = null;

$editId = filter_var(
    $_GET['edit'] ?? null,
    FILTER_VALIDATE_INT
);

if ($editId) {

    $editStmt = $pdo->prepare("
        SELECT a.*
        FROM assignments a
        INNER JOIN course_sections cs
            ON cs.id = a.section_id
        WHERE a.id = ?
          AND cs.doctor_id = ?
    ");

    $editStmt->execute([
        $editId,
        $doctorId
    ]);

    $editing = $editStmt->fetch(PDO::FETCH_ASSOC);
}

// Load all assignments
$assignmentsStmt = $pdo->prepare("
    SELECT
        a.id,
        a.section_id,
        a.title,
        a.due_date,
        a.max_marks,
        a.attachment_path,
        c.course_code,
        c.course_name,
        cs.section_number,
        cs.semester,
        cs.academic_year,
        (
            SELECT COUNT(*)
            FROM submissions s
            WHERE s.assignment_id = a.id
        ) AS submission_count
    FROM assignments a
    INNER JOIN course_sections cs
        ON cs.id = a.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    WHERE cs.doctor_id = ?
    ORDER BY a.due_date DESC, a.id DESC
");

$assignmentsStmt->execute([$doctorId]);
$assignments = $assignmentsStmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Assignments - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .assignment-notice {
            padding: 15px 20px;
            border-radius: 10px;
            margin: 20px 0;
            font-weight: 600;
        }

        .assignment-notice.success {
            background: #e8f7ee;
            color: #176438;
        }

        .assignment-notice.error {
            background: #fff0f0;
            color: #a12323;
        }

        .assignment-section-details,
        .assignment-submissions-count {
            display: block;
            margin-top: 5px;
            color: #64748b;
            font-size: 12px;
        }

        .assignment-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .assignment-actions form {
            margin: 0;
        }

        .assignment-action-btn {
            display: inline-block;
            text-decoration: none;
            cursor: pointer;
            font: inherit;
        }

        .assignment-action-btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        .manage-assignments-table-wrapper {
            overflow-x: auto;
        }

        .manage-assignments-table {
            min-width: 850px;
        }

        .attachment-help {
            color: #64748b;
            font-size: 13px;
            margin: 8px 0;
        }

        .attachment-link {
            color: #2463b4;
            text-decoration: underline;
        }

        .upload-input {
            display: block;
            width: 100%;
            padding: 12px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            background: white;
        }

        .attachment-existing {
            margin-top: 12px;
            padding: 12px;
            background: #f4f7fc;
            border-radius: 9px;
        }

        .attachment-existing label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-top: 10px;
        }
    </style>
</head>

<body class="manage-assignments-page">

    <!-- Doctor Navbar -->
    <header class="navbar doctor-dashboard-navbar">

        <div class="logo">
            🎓 Smart University
        </div>

        <nav class="nav-links">
            <a href="doctor-dashboard.php">Dashboard</a>
            <a href="doctor-courses.php">My Courses</a>
            <a href="manage-course-offerings.php">Course Offerings</a>
            
            <a href="manage-grades.php">
                Manage Grades
            <a href="manage-assignments.php">Manage Assignments</a>
            <a href="attendance.php">Attendance</a>
            <a href="index.html">Home</a>
            <a href="api/logout.php">Logout</a>
        </nav>

    </header>

    <main class="manage-assignments-main">

        <!-- Page Header -->
        <section class="manage-assignments-hero">

            <div class="manage-assignments-hero-content">

                <span class="manage-assignments-label">
                    FACULTY PORTAL
                </span>

                <h1>Manage Assignments</h1>

                <p>
                    Create assignments, organize deadlines,
                    and manage student submissions in one place.
                </p>

            </div>

            <div class="manage-assignments-hero-icon">
                📝
            </div>

        </section>

        <!-- Feedback Message -->
        <?php if ($notice): ?>

            <div
                class="assignment-notice <?= $notice['type'] === 'success'
                    ? 'success'
                    : 'error' ?>"
                role="status"
            >
                <?= h($notice['text']) ?>
            </div>

        <?php endif; ?>

        <!-- Create or Edit Assignment -->
        <section class="manage-assignments-content">

            <div class="manage-assignments-heading">

                <div>

                    <h2>
                        <?= $editing
                            ? 'Edit Assignment'
                            : 'Create New Assignment' ?>
                    </h2>

                    <p>
                        Add assignment details and optional
                        PDF, Word or PowerPoint files.
                    </p>

                </div>

            </div>

            <div class="manage-assignment-form-card">

                <?php if (!$sections): ?>

                    <p>
                        No teaching sections found.
                        <a href="manage-course-offerings.php">
                            Create a section first
                        </a>.
                    </p>

                <?php else: ?>

                    <form
                        method="post"
                        enctype="multipart/form-data"
                        id="assignment-form"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= h($csrfToken) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="<?= $editing ? 'update' : 'create' ?>"
                        >

                        <input
                            type="hidden"
                            name="assignment_id"
                            value="<?= $editing ? (int)$editing['id'] : '' ?>"
                        >

                        <div class="assignment-form-row">

                            <div class="assignment-form-group">

                                <label for="section_id">
                                    Select Course / Section
                                </label>

                                <select
                                    name="section_id"
                                    id="section_id"
                                    required
                                >

                                    <option value="">
                                        Choose a section
                                    </option>

                                    <?php foreach ($sections as $section): ?>

                                        <option
                                            value="<?= (int)$section['id'] ?>"
                                            <?= $editing &&
                                                (int)$editing['section_id'] ===
                                                (int)$section['id']
                                                ? 'selected'
                                                : '' ?>
                                        >
                                            <?= h(
                                                $section['course_code'] .
                                                ' - ' .
                                                $section['course_name'] .
                                                ' | Section ' .
                                                $section['section_number'] .
                                                ' | ' .
                                                $section['semester'] .
                                                ' ' .
                                                $section['academic_year']
                                            ) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>

                            <div class="assignment-form-group">

                                <label for="title">
                                    Assignment Title
                                </label>

                                <input
                                    type="text"
                                    id="title"
                                    name="title"
                                    maxlength="255"
                                    placeholder="Enter assignment title"
                                    value="<?= h($editing['title'] ?? '') ?>"
                                    required
                                >

                            </div>

                        </div>

                        <div class="assignment-form-group">

                            <label for="description">
                                Description
                            </label>

                            <textarea
                                id="description"
                                name="description"
                                rows="4"
                                placeholder="Enter assignment instructions"
                                required
                            ><?= h($editing['description'] ?? '') ?></textarea>

                        </div>

                        <div class="assignment-form-row">

                            <div class="assignment-form-group">

                                <label for="due-date">
                                    Due Date
                                </label>

                                <input
                                    type="date"
                                    id="due-date"
                                    name="due_date"
                                    value="<?= h(
                                        isset($editing['due_date'])
                                            ? substr(
                                                $editing['due_date'],
                                                0,
                                                10
                                            )
                                            : ''
                                    ) ?>"
                                    required
                                >

                            </div>

                            <div class="assignment-form-group">

                                <label for="total-marks">
                                    Total Marks
                                </label>

                                <input
                                    type="number"
                                    id="total-marks"
                                    name="max_marks"
                                    min="1"
                                    max="1000"
                                    step="1"
                                    placeholder="Enter total marks"
                                    value="<?= h(
                                        $editing['max_marks'] ?? ''
                                    ) ?>"
                                    required
                                >

                            </div>

                        </div>

                        <!-- Assignment Attachment -->
                        <div class="assignment-form-group">

                            <label for="attachment">
                                Attach Assignment File (Optional)
                            </label>

                            <input
                                class="upload-input"
                                type="file"
                                name="attachment"
                                id="attachment"
                                accept=".pdf,.doc,.docx,.ppt,.pptx"
                            >

                            <p class="attachment-help">
                                PDF, Word (.doc/.docx) or
                                PowerPoint (.ppt/.pptx).
                                Maximum file size: 20 MB.
                            </p>

                            <?php if (
                                $editing &&
                                $editing['attachment_path']
                            ): ?>

                                <div class="attachment-existing">

                                    <strong>
                                        Current attachment:
                                    </strong>

                                    <a
                                        class="attachment-link"
                                        href="download-assignment-file.php?id=<?= (int)$editing['id'] ?>"
                                    >
                                        Download current file
                                    </a>

                                    <div>
                                        <label>
                                            <input
                                                type="checkbox"
                                                name="remove_attachment"
                                                value="1"
                                            >
                                            Remove current attachment
                                        </label>
                                    </div>

                                    <p class="attachment-help">
                                        Selecting a new file replaces
                                        the existing attachment.
                                    </p>

                                </div>

                            <?php endif; ?>

                        </div>

                        <div class="assignment-form-buttons">

                            <button
                                type="submit"
                                class="create-assignment-btn"
                            >
                                <?= $editing
                                    ? 'Save Changes'
                                    : 'Create Assignment' ?>
                            </button>

                            <?php if ($editing): ?>

                                <a
                                    href="manage-assignments.php"
                                    class="cancel-assignment-btn"
                                    style="text-decoration:none;display:inline-block;"
                                >
                                    Cancel Edit
                                </a>

                            <?php endif; ?>

                        </div>

                    </form>

                <?php endif; ?>

            </div>

        </section>

        <!-- My Assignments -->
        <section class="manage-assignments-list-section">

            <div class="manage-assignments-heading">

                <div>

                    <h2>My Assignments</h2>

                    <p>
                        View and manage your course assignments.
                    </p>

                </div>

                <span class="manage-assignments-count">
                    <?= count($assignments) ?>
                    <?= count($assignments) === 1
                        ? 'Assignment'
                        : 'Assignments' ?>
                </span>

            </div>

            <div class="manage-assignments-table-card">

                <div class="manage-assignments-table-wrapper">

                    <table class="manage-assignments-table">

                        <thead>
                            <tr>
                                <th>Course / Section</th>
                                <th>Assignment</th>
                                <th>Due Date</th>
                                <th>Total Marks</th>
                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$assignments): ?>

                                <tr>
                                    <td
                                        colspan="5"
                                        class="manage-assignments-empty"
                                    >
                                        No assignments available.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($assignments as $assignment): ?>

                                    <tr>

                                        <td>

                                            <strong>
                                                <?= h($assignment['course_code']) ?>
                                            </strong>

                                            <span class="assignment-section-details">
                                                <?= h($assignment['course_name']) ?>
                                            </span>

                                            <span class="assignment-section-details">
                                                Section
                                                <?= h($assignment['section_number']) ?>
                                            </span>

                                            <span class="assignment-section-details">
                                                <?= h(
                                                    $assignment['semester'] .
                                                    ' ' .
                                                    $assignment['academic_year']
                                                ) ?>
                                            </span>

                                        </td>

                                        <td>

                                            <strong>
                                                <?= h($assignment['title']) ?>
                                            </strong>

                                            <span class="assignment-submissions-count">
                                                <?= (int)$assignment['submission_count'] ?>
                                                submission(s)
                                            </span>

                                            <?php if ($assignment['attachment_path']): ?>

                                                <span class="assignment-section-details">

                                                    <a
                                                        class="attachment-link"
                                                        href="download-assignment-file.php?id=<?= (int)$assignment['id'] ?>"
                                                    >
                                                        📎 Download attachment
                                                    </a>

                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>
                                            <?= h(
                                                substr(
                                                    $assignment['due_date'],
                                                    0,
                                                    10
                                                )
                                            ) ?>
                                        </td>

                                        <td>

                                            <span class="assignment-marks-badge">
                                                <?= h($assignment['max_marks']) ?>
                                                Marks
                                            </span>

                                        </td>

                                        <td>

                                            <div class="assignment-actions">

                                                <a
                                                    class="assignment-action-btn view-btn"
                                                    href="assignment-submissions.php?assignment=<?= (int)$assignment['id'] ?>"
                                                >
                                                    View Submissions
                                                </a>

                                                <a
                                                    class="assignment-action-btn edit-btn"
                                                    href="manage-assignments.php?edit=<?= (int)$assignment['id'] ?>"
                                                >
                                                    Edit
                                                </a>

                                                <?php if (
                                                    (int)$assignment['submission_count'] > 0
                                                ): ?>

                                                    <button
                                                        type="button"
                                                        class="assignment-action-btn delete-btn"
                                                        disabled
                                                        title="Cannot delete an assignment with submissions"
                                                    >
                                                        Protected
                                                    </button>

                                                <?php else: ?>

                                                    <form
                                                        method="post"
                                                        onsubmit="return confirm('Delete this assignment and its attachment?');"
                                                    >

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?= h($csrfToken) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="delete"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="assignment_id"
                                                            value="<?= (int)$assignment['id'] ?>"
                                                        >

                                                        <button
                                                            type="submit"
                                                            class="assignment-action-btn delete-btn"
                                                        >
                                                            Delete
                                                        </button>

                                                    </form>

                                                <?php endif; ?>

                                            </div>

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

    <script>
        const assignmentForm =
            document.getElementById('assignment-form');

        if (assignmentForm) {

            assignmentForm.addEventListener('submit', function(event) {

                const fileInput =
                    document.getElementById('attachment');

                if (
                    fileInput.files.length &&
                    fileInput.files[0].size > 20 * 1024 * 1024
                ) {
                    event.preventDefault();

                    alert('File must be 20 MB or smaller.');
                }
            });
        }
    </script>

</body>
</html>
