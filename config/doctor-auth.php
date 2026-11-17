
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "doctor"
) {
    header("Location: /Smart-University-Portal/login.html");
    exit;
}
?>
