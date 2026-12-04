<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function adminPrompt(string $label): string
{
    fwrite(STDOUT, $label . ': ');
    return trim((string) fgets(STDIN));
}

$name = adminPrompt('Full name');
$email = adminPrompt('Email');
$universityId = adminPrompt('University ID');
if ($name === '' || strlen($name) > 100 || strlen($email) > 150
    || !filter_var($email, FILTER_VALIDATE_EMAIL) || $universityId === '' || strlen($universityId) > 30) {
    fwrite(STDERR, "Enter a valid name, email, and University ID.\n");
    exit(1);
}

require __DIR__ . '/../config/db.php';
$password = bin2hex(random_bytes(16));
try {
    $insert = $pdo->prepare(
        "INSERT INTO users (full_name, email, student_number, role, password) VALUES (?, ?, ?, 'admin', ?)"
    );
    $insert->execute([$name, $email, $universityId, password_hash($password, PASSWORD_DEFAULT)]);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    fwrite(STDERR, "Could not create the account. Check that the migration is applied and the email and ID are unique.\n");
    exit(1);
}
fwrite(STDOUT, "Admin account created. Store this generated password securely.\n" . $password . "\n");
