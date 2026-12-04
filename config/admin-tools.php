<?php
require_once __DIR__ . '/admin-auth.php';
require_once __DIR__ . '/db.php';

function adminEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function adminQuery(PDO $pdo, string $sql, array $values = []): PDOStatement
{
    $statement = $pdo->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function adminAudit(PDO $pdo, string $action, string $entity, int $id, ?array $before, ?array $after): void
{
    adminQuery($pdo, 'INSERT INTO admin_audit_log
        (admin_id, admin_name, action, entity, record_id, previous_value, updated_value)
        VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $_SESSION['user_id'], $_SESSION['full_name'], $action, $entity, $id,
        $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
        $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
    ]);
}

function adminRequireToken(): void
{
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals(portalToken(), $token)) {
        http_response_code(403);
        exit('Invalid form token.');
    }
}
