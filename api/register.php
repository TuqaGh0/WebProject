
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

$role = $data["role"] ?? "";
$name = trim($data["full_name"] ?? "");
$universityId = trim($data["university_id"] ?? "");
$email = trim($data["email"] ?? "");
$password = $data["password"] ?? "";
$confirmPassword = $data["confirm_password"] ?? "";

if (!in_array($role, ["student", "doctor"], true)) {
    respond("Please select a valid role.");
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

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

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
    error_log($e->getMessage());
    respond("Registration failed. Please try again.", false, 500);
}
?>
