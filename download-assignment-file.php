<?php
require_once __DIR__ . '/config/session.php';
portalSession();

require_once __DIR__ . '/config/db.php';

$userId = (int)($_SESSION['user_id'] ?? 0);

$assignmentId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$userId || !$assignmentId) {
    http_response_code(403);
    exit('Access denied.');
}

// Check user role
$userStmt = $pdo->prepare("
    SELECT role
    FROM users
    WHERE id = ? AND is_active = 1
");

$userStmt->execute([$userId]);
$role = $userStmt->fetchColumn();

if (!in_array($role, ['doctor', 'student'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

// Find assignment attachment
$assignmentStmt = $pdo->prepare("
    SELECT
        a.attachment_path,
        cs.doctor_id,
        cs.id AS section_id
    FROM assignments a
    INNER JOIN course_sections cs
        ON cs.id = a.section_id
    WHERE a.id = ?
");

$assignmentStmt->execute([$assignmentId]);

$assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

if (!$assignment || !$assignment['attachment_path']) {
    http_response_code(404);
    exit('Attachment not found.');
}

// Check permission
if ($role === 'doctor') {

    $allowed =
        (int)$assignment['doctor_id'] === $userId;

} else {

    $enrollStmt = $pdo->prepare("
        SELECT 1
        FROM enrollments
        WHERE student_id = ?
          AND section_id = ?
        LIMIT 1
    ");

    $enrollStmt->execute([
        $userId,
        $assignment['section_id']
    ]);

    $allowed = (bool)$enrollStmt->fetchColumn();
}

if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}

// Validate stored filename
$filename = $assignment['attachment_path'];

if (!preg_match(
    '/^[a-f0-9]{40}\.(pdf|doc|docx|ppt|pptx)$/',
    $filename
)) {
    http_response_code(404);
    exit('Attachment not found.');
}

$filePath = __DIR__ .
    '/uploads/assignment-files/' .
    $filename;

if (!is_file($filePath)) {
    http_response_code(404);
    exit('Attachment file missing.');
}

// Download MIME types
$types = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' =>
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' =>
        'application/vnd.openxmlformats-officedocument.presentationml.presentation'
];

$extension = strtolower(
    pathinfo($filename, PATHINFO_EXTENSION)
);

// Clear output buffers
while (ob_get_level()) {
    ob_end_clean();
}

// Send download
header('Content-Type: ' . $types[$extension]);

header(
    'Content-Disposition: attachment; filename="assignment-' .
    $assignmentId . '.' . $extension . '"'
);

header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($filePath);
exit;
