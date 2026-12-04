<?php
require_once __DIR__ . '/../config/student-auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function advisorResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    advisorResponse(405, ['error' => 'Use POST to send a question.']);
}

$raw = file_get_contents('php://input', false, null, 0, 16500);
$input = json_decode($raw ?: '', true);
$token = $input['csrf'] ?? null;
if (!is_string($token) || !hash_equals(portalToken(), $token)) {
    advisorResponse(403, ['error' => 'Refresh the page and try again.']);
}

if (($input['action'] ?? '') === 'reset') {
    unset($_SESSION['advisor_conversation']);
    advisorResponse(200, []);
}

$question = $input['question'] ?? null;
$language = $input['language'] ?? 'en';
if (!is_string($question) || trim($question) === '' || preg_match('/^.{1,2000}$/usD', $question) !== 1
    || !in_array($language, ['en', 'ar', 'levantine'], true)) {
    advisorResponse(422, ['error' => 'Enter a question of up to 2,000 characters and choose an answer language.']);
}

require_once __DIR__ . '/../config/advisor-student.php';
$intent = advisorStudentIntent($question);
if ($intent !== null) {
    try {
        $arabic = $language !== 'en' || preg_match('/\p{Arabic}/u', $question);
        advisorResponse(200, advisorStudentAnswer($pdo, (int) $_SESSION['user_id'], $intent, (bool) $arabic));
    } catch (PDOException $error) {
        error_log($error->getMessage());
        advisorResponse(503, ['error' => 'Your academic record is temporarily unavailable. Please try again.']);
    }
}

$payload = json_encode([
    'question' => trim($question),
    'language' => $language === 'en' ? 'en' : 'ar',
    'style' => $language === 'levantine' ? 'levantine' : 'formal',
    'conversation_id' => $_SESSION['advisor_conversation'] ?? null,
], JSON_THROW_ON_ERROR);

$context = stream_context_create(['http' => [
    'method' => 'POST',
    'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
    'content' => $payload,
    'timeout' => 150,
    'follow_location' => 0,
    'ignore_errors' => true,
]]);
set_time_limit(160);
$result = @file_get_contents('http://127.0.0.1:8000/api/chat', false, $context, 0, 1048576);
$status = isset($http_response_header[0]) ? (int) substr($http_response_header[0], 9, 3) : 0;
$data = is_string($result) ? json_decode($result, true) : null;
if ($status === 429) {
    advisorResponse(429, ['error' => 'Daleel is busy. Try again in a moment.']);
}
if ($status !== 200 || !is_string($data['answer'] ?? null) || !is_string($data['conversation_id'] ?? null)) {
    advisorResponse(503, ['error' => 'Daleel is currently unavailable. Try again later.']);
}

$_SESSION['advisor_conversation'] = $data['conversation_id'];
advisorResponse(200, [
    'answer' => $data['answer'],
    'clarification_question' => $data['clarification_question'] ?? null,
    'sources' => $data['sources'] ?? [],
    'limitations' => $data['limitations'] ?? [],
]);
