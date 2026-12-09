<?php
require_once __DIR__ . '/config/student-auth.php';
require_once __DIR__ . '/config/db.php';

$studentId = (int)$_SESSION['user_id'];

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function assignmentDeadline($value) {
    $value = (string)$value;

    if (strlen($value) === 10) {
        $value .= ' 23:59:59';
    }

    return strtotime($value);
}

function validateSubmissionFile(array $file) {
    if (
        ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        !is_uploaded_file($file['tmp_name'] ?? '')
    ) {
        throw new RuntimeException('Please choose a valid file.');
    }

    if ($file['size'] < 1 || $file['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('File size must not exceed 10 MB.');
    }

    $extension = strtolower(
        pathinfo($file['name'], PATHINFO_EXTENSION)
    );

    $allowed = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'zip'];

    if (!in_array($extension, $allowed, true)) {
        throw new RuntimeException(
            'Allowed files: PDF, Word, PowerPoint or ZIP.'
        );
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))
        ->file($file['tmp_name']);

    if ($extension === 'pdf') {
        $handle = fopen($file['tmp_name'], 'rb');
        $signature = fread($handle, 5);
        fclose($handle);

        if (
            $signature !== '%PDF-' ||
            $mime !== 'application/pdf'
        ) {
            throw new RuntimeException('Invalid PDF file.');
        }
    } elseif (in_array($extension, ['docx', 'pptx', 'zip'], true)) {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException(
                'PHP ZIP extension must be enabled.'
            );
        }

        $zip = new ZipArchive();

        if ($zip->open($file['tmp_name']) !== true) {
            throw new RuntimeException('Invalid ZIP/Office file.');
        }

        if ($extension === 'docx') {
            $valid =
                $zip->locateName('[Content_Types].xml') !== false &&
                $zip->locateName('word/document.xml') !== false;
        } elseif ($extension === 'pptx') {
            $valid =
                $zip->locateName('[Content_Types].xml') !== false &&
                $zip->locateName('ppt/presentation.xml') !== false;
        } else {
            $valid = true;
        }

        $zip->close();

        if (!$valid) {
            throw new RuntimeException(
                'File content does not match its extension.'
            );
        }
    } else {
        $handle = fopen($file['tmp_name'], 'rb');
        $signature = fread($handle, 8);
        fclose($handle);

        if ($signature !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new RuntimeException('Invalid Office file.');
        }
    }

    return $extension;
}

if (empty($_SESSION['student_assignment_csrf'])) {
    $_SESSION['student_assignment_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['student_assignment_csrf'];

$uploadDirectory = __DIR__ . '/uploads/student-submissions';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $savedFile = null;

    try {
        if (!hash_equals(
            $csrfToken,
            (string)($_POST['csrf_token'] ?? '')
        )) {
            throw new RuntimeException('Invalid request token.');
        }

        $assignmentId = filter_var(
            $_POST['assignment_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$assignmentId) {
            throw new RuntimeException('Invalid assignment.');
        }

        $pdo->beginTransaction();

        $assignmentStmt = $pdo->prepare("
            SELECT a.id, a.due_date
            FROM assignments a
            INNER JOIN enrollments e
                ON e.section_id = a.section_id
            WHERE a.id = ?
              AND e.student_id = ?
            FOR UPDATE
        ");

        $assignmentStmt->execute([
            $assignmentId,
            $studentId
        ]);

        $assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$assignment) {
            throw new RuntimeException(
                'You are not enrolled in this assignment section.'
            );
        }

        $deadline = assignmentDeadline($assignment['due_date']);

        if (!$deadline || time() > $deadline) {
            throw new RuntimeException(
                'The submission deadline has passed.'
            );
        }

        $existingStmt = $pdo->prepare("
            SELECT id, grade
            FROM submissions
            WHERE assignment_id = ?
              AND student_id = ?
            FOR UPDATE
        ");

        $existingStmt->execute([
            $assignmentId,
            $studentId
        ]);

        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        $editing = ($_POST['submission_action'] ?? 'submit') === 'edit';
        if ($editing && (!$existing || $existing['grade'] !== null)) {
            throw new RuntimeException('This submission cannot be edited.');
        }
        if (!$editing && $existing) {
            throw new RuntimeException('You have already submitted this assignment.');
        }

        $file = $_FILES['submission_file'] ?? [];
        $extension = validateSubmissionFile($file);

        if (!is_dir($uploadDirectory)) {
            if (
                !mkdir($uploadDirectory, 0750, true) &&
                !is_dir($uploadDirectory)
            ) {
                throw new RuntimeException(
                    'Cannot create submission folder.'
                );
            }
        }

        $denyFile = $uploadDirectory . '/.htaccess';

        if (
            !file_exists($denyFile) &&
            file_put_contents(
                $denyFile,
                "Require all denied\nDeny from all\n"
            ) === false
        ) {
            throw new RuntimeException(
                'Cannot secure submission folder.'
            );
        }

        $storedName = bin2hex(random_bytes(20)) . '.' . $extension;
        $savedFile = $uploadDirectory . '/' . $storedName;

        if (!move_uploaded_file(
            $file['tmp_name'],
            $savedFile
        )) {
            throw new RuntimeException(
                'Failed to save submission file.'
            );
        }

        if (time() > $deadline) {
            throw new RuntimeException('The submission deadline has passed.');
        }
        if ($editing) {
            $update = $pdo->prepare("UPDATE submissions SET file_path = ?, submitted_at = NOW() WHERE id = ? AND student_id = ? AND grade IS NULL");
            $update->execute([$storedName, $existing['id'], $studentId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('This submission cannot be edited.');
            }
        } else {
        $insertStmt = $pdo->prepare("
            INSERT INTO submissions
                (assignment_id, student_id, file_path, submitted_at)
            VALUES (?, ?, ?, NOW())
        ");

        $insertStmt->execute([
            $assignmentId,
            $studentId,
            $storedName
        ]);

        }

        $pdo->commit();

        $_SESSION['student_assignment_notice'] = [
            'type' => 'success',
            'text' => $editing ? 'Submission updated successfully!' : 'Assignment submitted successfully!'
        ];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($savedFile && is_file($savedFile)) {
            @unlink($savedFile);
        }

        if ($e instanceof RuntimeException) {
            $message = $e->getMessage();
        } else {
            error_log('Submission error: ' . $e->getMessage());
            $message = 'Could not submit the assignment.';
        }

        $_SESSION['student_assignment_notice'] = [
            'type' => 'error',
            'text' => $message
        ];
    }

    header('Location: assignments.php', true, 303);
    exit;
}

$notice = $_SESSION['student_assignment_notice'] ?? null;
unset($_SESSION['student_assignment_notice']);

$stmt = $pdo->prepare("
    SELECT
        a.id,
        a.title,
        a.description,
        a.due_date,
        a.max_marks,
        a.attachment_path,
        c.course_code,
        c.course_name,
        cs.section_number,
        s.id AS submission_id,
        s.submitted_at,
        s.grade,
        s.feedback
    FROM assignments a
    INNER JOIN course_sections cs
        ON cs.id = a.section_id
    INNER JOIN courses c
        ON c.id = cs.course_id
    INNER JOIN enrollments e
        ON e.section_id = cs.id
       AND e.student_id = ?
    LEFT JOIN submissions s
        ON s.assignment_id = a.id
       AND s.student_id = ?
    ORDER BY a.due_date ASC, a.id DESC
");

$stmt->execute([$studentId, $studentId]);
$assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Assignments & Exams - Smart University</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        .student-assignment-notice {
            margin: 20px 0;
            padding: 15px 20px;
            border-radius: 10px;
            font-weight: 600;
        }

        .student-assignment-notice.success {
            background: #e7f7ee;
            color: #176438;
        }

        .student-assignment-notice.error {
            background: #fff0f0;
            color: #a12323;
        }

        .student-task-details {
            display: block;
            color: #64748b;
            font-size: 12px;
            margin-top: 6px;
            line-height: 1.5;
        }

        .student-task-description {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            max-width: 320px;
        }

        .student-attachment-link {
            display: inline-block;
            color: #2463b4;
            font-weight: 600;
            text-decoration: none;
            margin-top: 8px;
        }

        .student-attachment-link:hover {
            text-decoration: underline;
        }

        .student-assignment-actions {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 8px;
        }

        .student-assignment-actions .student-submit-btn {
            cursor: pointer;
        }

        .student-assignments-table-wrapper {
            overflow-x: auto;
        }

        .student-assignments-table {
            min-width: 850px;
        }

        .student-assignment-mark {
            font-size: 12px;
            color: #173b70;
            font-weight: 600;
        }

        .student-upload-group input[type="file"] {
            display: block;
            width: 100%;
            margin-top: 10px;
        }

        .student-submission-section[hidden] {
            display: none !important;
        }

        .student-assignment-empty {
            text-align: center;
            padding: 35px;
            color: #64748b;
        }
    </style>
</head>

<body class="assignments-page">

    <!-- Student Navbar -->
    <header class="navbar" id="main-navbar"></header>

    <main class="student-assignments-main">

        <section class="student-assignments-hero">

            <div class="student-assignments-hero-content">

                <span class="student-assignments-label">
                    STUDENT PORTAL
                </span>

                <h1>Assignments & Exams</h1>

                <p>
                    Stay on top of your academic tasks,
                    upcoming exams, and assignment deadlines.
                </p>

            </div>

            <div class="student-assignments-hero-icon">
                📝
            </div>

        </section>

        <?php if ($notice): ?>
            <div
                class="student-assignment-notice <?= $notice['type'] === 'success'
                    ? 'success'
                    : 'error' ?>"
                role="status"
            >
                <?= h($notice['text']) ?>
            </div>
        <?php endif; ?>

        <section class="student-assignments-content">

            <div class="student-assignments-heading">

                <div>
                    <h2>My Academic Tasks</h2>
                    <p>
                        Track your course assignments and deadlines.
                    </p>
                </div>

                <span class="student-assignments-count">
                    <?= count($assignments) ?>
                    <?= count($assignments) === 1 ? 'Task' : 'Tasks' ?>
                </span>

            </div>

            <div class="student-assignments-table-card">

                <div class="student-assignments-table-wrapper">

                    <table class="student-assignments-table">

                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Task</th>
                                <th>Type</th>
                                <th>Due Date</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$assignments): ?>

                                <tr>
                                    <td
                                        colspan="6"
                                        class="student-assignment-empty"
                                    >
                                        No assignments available for your
                                        registered courses yet.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($assignments as $task): ?>

                                    <?php
                                        $submitted = !empty(
                                            $task['submission_id']
                                        );

                                        $deadline = assignmentDeadline(
                                            $task['due_date']
                                        );

                                        $expired = !$deadline ||
                                            time() > $deadline;

                                        $canSubmit = !$submitted && !$expired;
                                        $canEdit = $submitted && !$expired && $task['grade'] === null;

                                        $dueLabel = date(
                                            'M d, Y',
                                            strtotime($task['due_date'])
                                        );
                                    ?>

                                    <tr>

                                        <td>
                                            <?= h($task['course_name']) ?>

                                            <span class="student-task-details">
                                                <?= h($task['course_code']) ?>
                                                — Section
                                                <?= h($task['section_number']) ?>
                                            </span>
                                        </td>

                                        <td class="student-task-name">

                                            <strong>
                                                <?= h($task['title']) ?>
                                            </strong>

                                            <span
                                                class="student-task-details student-task-description"
                                            ><?= h($task['description']) ?></span>

                                            <span class="student-task-details">
                                                Total Marks:
                                                <?= h($task['max_marks']) ?>
                                            </span>

                                            <?php if ($task['attachment_path']): ?>

                                                <a
                                                    class="student-attachment-link"
                                                    href="download-assignment-file.php?id=<?= (int)$task['id'] ?>"
                                                >
                                                    📎 Download Assignment File
                                                </a>

                                            <?php endif; ?>

                                        </td>

                                        <td>
                                            <span class="student-task-type">
                                                Assignment
                                            </span>
                                        </td>

                                        <td>
                                            <?= h($dueLabel) ?>
                                        </td>

                                        <td>

                                            <?php if ($submitted): ?>

                                                <span
                                                    class="student-task-status status-completed"
                                                >
                                                    Submitted
                                                </span>

                                                <?php if ($task['grade'] !== null): ?>

                                                    <span class="student-task-details student-assignment-mark">
                                                        Grade:
                                                        <?= h($task['grade']) ?>
                                                        /
                                                        <?= h($task['max_marks']) ?>
                                                    </span>

                                                    <?php if ($task['feedback']): ?>
                                                        <span class="student-task-details">
                                                            Feedback:
                                                            <?= h($task['feedback']) ?>
                                                        </span>
                                                    <?php endif; ?>

                                                <?php endif; ?>

                                            <?php elseif ($expired): ?>

                                                <span
                                                    class="student-task-status status-pending"
                                                >
                                                    Closed
                                                </span>

                                            <?php else: ?>

                                                <span
                                                    class="student-task-status status-pending"
                                                >
                                                    Pending
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <div class="student-assignment-actions">

                                                <?php if ($canSubmit): ?>

                                                    <button
                                                        type="button"
                                                        class="student-submit-btn open-submission"
                                                        data-id="<?= (int)$task['id'] ?>"
                                                        data-title="<?= h($task['title']) ?>"
                                                    >
                                                        Submit Assignment
                                                    </button>

                                                <?php elseif ($submitted): ?>

                                                    <?php if ($canEdit): ?>
                                                        <button type="button" class="student-submit-btn open-submission" data-mode="edit" data-id="<?= (int)$task['id'] ?>" data-title="<?= h($task['title']) ?>">Edit Submission</button>
                                                    <?php endif; ?>

                                                    <span class="student-submitted-label">
                                                        Submitted
                                                    </span>

                                                    <a
                                                        class="student-attachment-link"
                                                        href="download-student-submission.php?id=<?= (int)$task['submission_id'] ?>"
                                                    >
                                                        Download My Submission
                                                    </a>

                                                <?php else: ?>

                                                    <span class="student-task-no-action">
                                                        Deadline Passed
                                                    </span>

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

        <section
            class="student-submission-section"
            id="submission-box"
            hidden
        >

            <div class="student-assignments-heading">

                <div>
                    <h2 id="submission-heading">Submit Assignment</h2>
                    <p id="submission-description">Select your completed assignment file.</p>
                </div>

            </div>

            <div class="student-submission-card">

                <form
                    method="post"
                    enctype="multipart/form-data"
                    id="submission-form"
                >
                    <input type="hidden" name="submission_action" id="submission-action" value="submit">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="assignment_id"
                        id="selected-assignment-id"
                    >

                    <div class="student-selected-assignment">

                        <span>Selected Assignment</span>

                        <strong id="selected-assignment">
                            Assignment
                        </strong>

                    </div>

                    <div class="student-upload-group">

                        <label for="assignment-file">
                            Upload Your File
                        </label>

                        <input
                            type="file"
                            id="assignment-file"
                            name="submission_file"
                            accept=".pdf,.doc,.docx,.ppt,.pptx,.zip"
                            required
                        >

                        <p class="submission-file-note">
                            Accepted formats: PDF, Word,
                            PowerPoint and ZIP.
                            Maximum file size: 10 MB.
                        </p>

                    </div>

                    <div class="submission-buttons">

                        <button
                            type="submit"
                            class="confirm-submit-btn" id="submission-confirm"
                        >
                            Submit Assignment
                        </button>

                        <button
                            type="button"
                            class="cancel-submit-btn"
                            id="cancel-submission"
                        >
                            Cancel
                        </button>

                    </div>

                    <p
                        id="submission-message"
                        class="student-submission-message"
                        role="status"
                    ></p>

                </form>

            </div>

        </section>

    </main>

    <script>
        const submissionBox =
            document.getElementById('submission-box');

        const selectedAssignment =
            document.getElementById('selected-assignment');

        const selectedAssignmentId =
            document.getElementById('selected-assignment-id');

        const fileInput =
            document.getElementById('assignment-file');

        const message =
            document.getElementById('submission-message');

        document.querySelectorAll('.open-submission')
            .forEach(function(button) {

                button.addEventListener('click', function() {

                    selectedAssignmentId.value =
                        button.dataset.id;

                    selectedAssignment.textContent =
                        button.dataset.title;

                    const editing = button.dataset.mode === 'edit';
                    document.getElementById('submission-action').value = editing ? 'edit' : 'submit';
                    document.getElementById('submission-heading').textContent = editing ? 'Edit Submission' : 'Submit Assignment';
                    document.getElementById('submission-description').textContent = editing ? 'Choose a replacement file. Your current submission stays saved until the update succeeds.' : 'Select your completed assignment file.';
                    document.getElementById('submission-confirm').textContent = editing ? 'Save Changes' : 'Submit Assignment';
                    fileInput.value = '';
                    message.textContent = '';

                    submissionBox.hidden = false;

                    submissionBox.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                });
            });

        document.getElementById('cancel-submission')
            .addEventListener('click', function() {

                submissionBox.hidden = true;
                fileInput.value = '';
                message.textContent = '';
            });

        document.getElementById('submission-form')
            .addEventListener('submit', function(event) {

                if (!fileInput.files.length) {
                    event.preventDefault();
                    message.textContent =
                        'Please choose a file first.';
                    return;
                }

                const file = fileInput.files[0];

                const allowed = [
                    'pdf', 'doc', 'docx',
                    'ppt', 'pptx', 'zip'
                ];

                const extension =
                    file.name.split('.').pop().toLowerCase();

                if (!allowed.includes(extension)) {
                    event.preventDefault();
                    message.textContent =
                        'Invalid file type.';
                    return;
                }

                if (file.size > 10 * 1024 * 1024) {
                    event.preventDefault();
                    message.textContent =
                        'Maximum file size is 10 MB.';
                }
            });
    </script>

    <script src="js/navbar.js"></script>

</body>
</html>
