<?php
function portalSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start([
            'use_strict_mode' => 1,
            'cookie_httponly' => 1,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
    }
}

function portalToken(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function requirePortalRole(string $role): void
{
    portalSession();
    if (isset($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === $role) {
        global $pdo;
        require_once __DIR__ . '/db.php';
        $account = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND role = ? AND is_active = 1');
        $account->execute([$_SESSION['user_id'], $role]);
        if ($account->fetchColumn()) {
            return;
        }
        $_SESSION = [];
    }

    header('Location: /Smart-University-Portal/login.html');
    exit;
}
