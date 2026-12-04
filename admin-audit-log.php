<?php
require_once __DIR__ . '/config/admin-tools.php';

$entity = trim(filter_input(INPUT_GET, 'entity') ?? '');
$action = trim(filter_input(INPUT_GET, 'action') ?? '');
$entries = adminQuery($pdo, 'SELECT admin_name, action, entity, record_id, previous_value, updated_value, reason, created_at
    FROM admin_audit_log WHERE (? = \'\' OR entity = ?) AND (? = \'\' OR action = ?) ORDER BY id DESC LIMIT 100',
    [$entity, $entity, $action, $action])->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Audit Log - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
</head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome admin-page-heading">
        <div class="student-welcome-content"><h1>Audit Log</h1></div>
    </section>
    <section class="admin-panel">
        <form method="get">
            <label>Entity <input name="entity" value="<?= adminEscape($entity) ?>"></label>
            <label>Action <input name="action" value="<?= adminEscape($action) ?>"></label>
            <button type="submit" class="admin-button">Filter</button>
        </form>
        <p>Up to 100 most recent matching entries.</p>
        <?php if (!$entries): ?><p>No matching entries.</p><?php else: ?>
            <div class="admin-table"><table>
                <thead><tr><th>Administrator</th><th>Action</th><th>Entity</th><th>Record ID</th><th>Previous value</th><th>Updated value</th><th>Reason</th><th>Date and time</th></tr></thead>
                <tbody><?php foreach ($entries as $entry): ?><tr>
                    <?php foreach ($entry as $value): ?><td><?= adminEscape($value ?? '') ?></td><?php endforeach ?>
                </tr><?php endforeach ?></tbody>
            </table></div>
        <?php endif ?>
    </section>
</main>
</body>
</html>
