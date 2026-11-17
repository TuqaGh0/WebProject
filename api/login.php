
<?php
header("Content-Type: application/json; charset=utf-8");

session_start();

require_once __DIR__ . "/../config/db.php";

function respond($success, $message, $role = null) {
    echo json_encode([
        "success" => $success,
        "message" => $message,
        "role" => $role
    ]);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    respond(false, "Method not allowed.");
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(false, "Invalid request.");
}

$role = $data["role"] ?? "";
$universityId = trim($data["university_id"] ?? "");
$password = $data["password"] ?? "";

if (!in_array($role, ["student", "doctor"], true)
    || $universityId === ""
    || $password === "") {
    respond(false, "Please fill in all fields.");
}

try {
    $stmt = $pdo->prepare(
        "SELECT id, full_name, password, role
         FROM users
         WHERE student_number = ? AND role = ?
         LIMIT 1"
    );

    $stmt->execute([$universityId, $role]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user["password"])) {
        respond(false, "Invalid University ID or password.");
    }

    session_regenerate_id(true);

    $_SESSION["user_id"] = $user["id"];
    $_SESSION["full_name"] = $user["full_name"];
    $_SESSION["role"] = $user["role"];

    respond(true, "Login successful!", $user["role"]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    respond(false, "Login failed. Please try again.");
}
?>
