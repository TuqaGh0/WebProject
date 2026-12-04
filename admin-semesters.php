<?php
require_once __DIR__ . '/config/admin-tools.php';
require_once __DIR__ . '/config/academic-semester.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$error = '';
$fields = ['start_date' => 'Semester start', 'end_date' => 'Semester end',
    'registration_start' => 'Registration opens', 'registration_end' => 'Registration closes'];
$columns = 'id, semester, academic_year, start_date, end_date, registration_open, registration_start,
    registration_end, is_active, archived_at';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireToken();
    try {
        $pdo->beginTransaction();
        $previousActive = activeAcademicSemester($pdo, true);
        $before = $id ? adminQuery($pdo, "SELECT $columns FROM academic_semesters WHERE id = ? FOR UPDATE", [$id])->fetch(PDO::FETCH_ASSOC) : null;
        if ($id && (!$before || $before['archived_at'])) {
            throw new DomainException('This semester cannot be edited.');
        }
        $action = $_POST['action'] ?? 'save';
        if ($before && $action === 'activate') {
            if ($previousActive && (int) $previousActive['id'] !== $id) {
                $oldId = (int) $previousActive['id'];
                $oldRow = adminQuery($pdo, "SELECT $columns FROM academic_semesters WHERE id = ?", [$oldId])->fetch(PDO::FETCH_ASSOC);
                adminQuery($pdo, 'UPDATE academic_semesters SET is_active = 0 WHERE id = ?', [$oldId]);
                adminAudit($pdo, 'deactivate', 'academic_semesters', $oldId, $oldRow, array_replace($oldRow, ['is_active' => 0]));
            }
            adminQuery($pdo, 'UPDATE academic_semesters SET is_active = 1 WHERE id = ?', [$id]);
        } elseif ($before && $action === 'archive') {
            if ($before['is_active'] || !$before['end_date'] || $before['end_date'] >= $pdo->query('SELECT CURRENT_DATE()')->fetchColumn()) {
                throw new DomainException('Only completed, inactive semesters can be archived.');
            }
            adminQuery($pdo, 'UPDATE academic_semesters SET archived_at = CURRENT_TIMESTAMP, registration_open = 0 WHERE id = ?', [$id]);
        } elseif ($action === 'save') {
            $semester = $before['semester'] ?? filter_input(INPUT_POST, 'semester');
            $year = $before['academic_year'] ?? trim(filter_input(INPUT_POST, 'academic_year') ?? '');
            if (!in_array($semester, ['First', 'Second', 'Summer'], true) || !preg_match('~^(\d{4})/(\d{4})$~', $year, $parts)
                || (int) $parts[2] !== (int) $parts[1] + 1) {
                throw new DomainException('Select a semester and enter consecutive years such as 2026/2027.');
            }
            $dates = [];
            foreach ($fields as $field => $label) {
                $value = filter_input(INPUT_POST, $field) ?: null;
                if ($value !== null) {
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                    if (!$date || $date->format('Y-m-d') !== $value) {
                        throw new DomainException('Enter a valid date for ' . $label . '.');
                    }
                }
                $dates[$field] = $value;
            }
            if (!$dates['start_date'] || ($dates['end_date'] && $dates['end_date'] < $dates['start_date'])
                || ($dates['registration_start'] && $dates['registration_end'] && $dates['registration_end'] < $dates['registration_start'])) {
                throw new DomainException('Enter the semester start and check the order of the dates.');
            }
            $values = [...array_values($dates), isset($_POST['registration_open']) ? 1 : 0];
            if ($before) {
                adminQuery($pdo, 'UPDATE academic_semesters SET start_date = ?, end_date = ?, registration_start = ?,
                    registration_end = ?, registration_open = ? WHERE id = ?', [...$values, $id]);
            } else {
                adminQuery($pdo, 'INSERT INTO academic_semesters (start_date, end_date, registration_start, registration_end,
                    registration_open, semester, academic_year) VALUES (?, ?, ?, ?, ?, ?, ?)', [...$values, $semester, $year]);
                $id = (int) $pdo->lastInsertId();
            }
        } else {
            throw new DomainException('Invalid semester action.');
        }
        $after = adminQuery($pdo, "SELECT $columns FROM academic_semesters WHERE id = ?", [$id])->fetch(PDO::FETCH_ASSOC);
        adminAudit($pdo, $action === 'save' ? ($before ? 'update' : 'create') : $action, 'academic_semesters', $id, $before, $after);
        $pdo->commit();
        $_SESSION['admin_notice'] = 'Semester saved.';
        header('Location: admin-semesters.php?id=' . $id, true, 303);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!$exception instanceof DomainException) {
            error_log($exception->getMessage());
        }
        $error = $exception instanceof DomainException ? $exception->getMessage()
            : 'The term could not be saved. Check for a duplicate semester and year.';
    }
}

$terms = $pdo->query("SELECT $columns FROM academic_semesters ORDER BY academic_year DESC, start_date DESC")->fetchAll(PDO::FETCH_ASSOC);
$record = $id ? adminQuery($pdo, "SELECT $columns FROM academic_semesters WHERE id = ?", [$id])->fetch(PDO::FETCH_ASSOC) : null;
$notice = $_SESSION['admin_notice'] ?? '';
unset($_SESSION['admin_notice']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Academic Semesters - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
    <script src="js/admin.js" defer></script>
</head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome admin-page-heading">
        <div class="student-welcome-content"><h1>Academic Semesters</h1></div>
    </section>
    <?php if ($error): ?><p role="alert"><?= adminEscape($error) ?></p><?php endif ?>
    <?php if ($notice): ?><p role="status"><?= adminEscape($notice) ?></p><?php endif ?>
    <?php if (empty($record['archived_at'])): ?>
        <section class="admin-panel">
            <h2><?= $record ? adminEscape($record['semester'] . ' ' . $record['academic_year']) : 'Add semester' ?></h2>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= adminEscape(portalToken()) ?>">
                <?php if (!$record): ?>
                    <label>Semester <select name="semester"><option>First</option><option>Second</option><option>Summer</option></select></label>
                    <label>Academic year <input name="academic_year" placeholder="2026/2027" required></label>
                <?php endif ?>
                <?php foreach ($fields as $field => $label): ?>
                    <label><?= adminEscape($label) ?> <input type="date" name="<?= adminEscape($field) ?>"
                        value="<?= adminEscape($record[$field] ?? '') ?>" <?= $field === 'start_date' ? 'required' : '' ?>></label>
                <?php endforeach ?>
                <label><input type="checkbox" name="registration_open" <?= !empty($record['registration_open']) ? 'checked' : '' ?>> Allow registration</label>
                <button class="admin-button" type="submit">Save</button>
                <?php if ($record && !$record['is_active']): ?>
                    <button type="submit" name="action" value="activate" data-confirm="Set this as the active semester?">Set active</button>
                    <button type="submit" name="action" value="archive" data-confirm="Archive this semester?">Archive</button>
                <?php endif ?>
            </form>
        </section>
    <?php endif ?>
    <section class="admin-panel">
        <h2>Semester records</h2>
        <a href="admin-semesters.php">Add a semester</a>
        <div class="admin-table"><table>
            <thead><tr><th>Semester</th><th>Academic year</th><th>Start date</th><th>End date</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($terms as $term): ?><tr>
                    <td><a href="?id=<?= (int) $term['id'] ?>"><?= adminEscape($term['semester']) ?></a></td>
                    <td><?= adminEscape($term['academic_year']) ?></td>
                    <td><?= adminEscape($term['start_date']) ?></td>
                    <td><?= adminEscape($term['end_date']) ?></td>
                    <td><?= $term['archived_at'] ? 'Archived' : ($term['is_active'] ? 'Active' : 'Inactive') ?></td>
                </tr><?php endforeach ?>
            </tbody>
        </table></div>
    </section>
</main>
</body>
</html>
