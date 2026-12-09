<?php
header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . "/../config/db.php";

function respond($message, $success = false, $status = 400) {
    http_response_code($success ? 200 : $status);

    echo json_encode([
        "success" => $success,
        "message" => $message
    ]);

    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond("Method not allowed.", false, 405);
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond("Invalid request.");
}

$fields = [
    "role",
    "full_name",
    "university_id",
    "email",
    "password",
    "confirm_password",
    "admin_code"
];

foreach ($fields as $field) {
    if (isset($data[$field]) && !is_string($data[$field])) {
        respond("Invalid input.");
    }
}

$role = $data["role"] ?? "";
$name = trim($data["full_name"] ?? "");
$universityId = trim($data["university_id"] ?? "");
$email = trim($data["email"] ?? "");
$password = $data["password"] ?? "";
$confirmPassword = $data["confirm_password"] ?? "";
$adminCode = $data["admin_code"] ?? "";

if (!in_array($role, ["student", "doctor", "admin"], true)) {
    respond("Please select a valid role.");
}

if ($role === "admin") {

    $registrationCode = getenv("PORTAL_ADMIN_REGISTRATION_CODE");
    if (!$registrationCode) {
        respond("Admin registration is unavailable.", false, 503);
    }

    if (!hash_equals($registrationCode, $adminCode)) {
        respond("Invalid admin registration code.", false, 403);
    }
}

if ($name === "" || $universityId === "" || $email === "") {
    respond("Please fill in all fields.");
}

if (strlen($name) > 100 || strlen($universityId) > 30 ||
    strlen($email) > 150) {
    respond("One or more fields are too long.");
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond("Invalid email address.");
}

if (strlen($password) < 8) {
    respond("Password must be at least 8 characters.");
}

if (strlen($password) > 72 || strpos($password, "\0") !== false) {
    respond("Invalid password length or characters.");
}

if ($password !== $confirmPassword) {
    respond("Passwords do not match.");
}

try {

    $check = $pdo->prepare(
        "SELECT id FROM users
         WHERE email = ? OR student_number = ?"
    );

    $check->execute([$email, $universityId]);

    if ($check->fetch()) {
        respond("Email or University ID already exists.");
    }

    $hashedPassword = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    $insert = $pdo->prepare(
        "INSERT INTO users
        (full_name, email, password, role, student_number)
        VALUES (?, ?, ?, ?, ?)"
    );

    $insert->execute([
        $name,
        $email,
        $hashedPassword,
        $role,
        $universityId
    ]);

    respond("Account created successfully!", true);

} catch (PDOException $e) {

    if ($e->getCode() === "23000") {
        respond("Account conflicts with existing data.", false, 409);
    }

    error_log($e->getMessage());

    respond("Registration failed. Please try again.", false, 500);
}
?>
