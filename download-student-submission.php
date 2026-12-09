<?php
require_once __DIR__ . '/config/session.php';
portalSession();

require_once __DIR__ . '/config/db.php';

$userId = (int)($_SESSION['user_id'] ?? 0);

$submissionId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$userId || !$submissionId) {
    http_response_code(403);
    exit('Access denied.');
}

// Get user role
$userStmt = $pdo->prepare("
    SELECT role
    FROM users
    WHERE id = ? AND is_active = 1
");

$userStmt->execute([$userId]);

$role = $userStmt->fetchColumn();

if (!in_array($role, ['student', 'doctor'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

// Find submitted file and its assignment
$stmt = $pdo->prepare("
    SELECT
        s.file_path,
        s.student_id,
        cs.doctor_id
    FROM submissions s
    INNER JOIN assignments a
        ON a.id = s.assignment_id
    INNER JOIN course_sections cs
        ON cs.id = a.section_id
    WHERE s.id = ?
");

$stmt->execute([$submissionId]);

$submission = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$submission) {
    http_response_code(404);
    exit('Submission not found.');
}

// Student can download their own file.
// Doctor can download submissions from their sections.
$allowed =
    (
        $role === 'student' &&
        (int)$submission['student_id'] === $userId
    ) ||
    (
        $role === 'doctor' &&
        (int)$submission['doctor_id'] === $userId
    );

if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}

// Validate stored filename
$filename = (string)$submission['file_path'];

if (!preg_match(
    '/^[a-f0-9]{40}\.(pdf|doc|docx|ppt|pptx|zip)$/',
    $filename
)) {
    http_response_code(404);
    exit('Invalid file.');
}

$filePath = __DIR__ .
    '/uploads/student-submissions/' .
    $filename;

if (!is_file($filePath)) {
    http_response_code(404);
    exit('File not found.');
}

$extension = strtolower(
    pathinfo($filename, PATHINFO_EXTENSION)
);

$mimeTypes = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' =>
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' =>
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'zip' => 'application/zip'
];

// Clear any previous output
while (ob_get_level()) {
    ob_end_clean();
}

// Send file to browser
header('Content-Type: ' . $mimeTypes[$extension]);

header(
    'Content-Disposition: attachment; filename="submission-' .
    $submissionId . '.' . $extension . '"'
);

header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($filePath);
exit;
