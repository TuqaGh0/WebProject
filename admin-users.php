<?php
require_once __DIR__ . '/config/admin-tools.php';

$role = $_GET['role'] ?? 'student';
if (!in_array($role, ['student', 'doctor'], true)) {
    http_response_code(404);
    exit;
}
$student = $role === 'student';
$title = $student ? 'Manage Students' : 'Manage Doctors';
$url = 'admin-users.php?role=' . $role;
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$columns = 'id, full_name, email, student_number, major_id, department_id, is_active';
$record = $id ? adminQuery($pdo, "SELECT $columns FROM users WHERE id = ? AND role = ?", [$id, $role])->fetch(PDO::FETCH_ASSOC) : null;
if ($id && !$record) {
    http_response_code(404);
    exit;
}
$majors = $pdo->query('SELECT id, major_name FROM majors ORDER BY major_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$departments = $pdo->query('SELECT id, department_name FROM departments ORDER BY department_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireToken();
    try {
        $pdo->beginTransaction();
        $before = $id ? adminQuery($pdo, "SELECT $columns FROM users WHERE id = ? AND role = ? FOR UPDATE", [$id, $role])->fetch(PDO::FETCH_ASSOC) : null;
        if ($id && !$before) {
            throw new DomainException('Account unavailable.');
        }
        $action = $_POST['action'] ?? 'save';
        if ($before && $action === 'status') {
            adminQuery($pdo, 'UPDATE users SET is_active = ? WHERE id = ?', [1 - (int) $before['is_active'], $id]);
        } elseif ($action === 'save') {
            $name = trim(filter_input(INPUT_POST, 'full_name') ?? '');
            $email = trim(filter_input(INPUT_POST, 'email') ?? '');
            $number = trim(filter_input(INPUT_POST, 'student_number') ?? '');
            $assignment = filter_input(INPUT_POST, 'assignment', FILTER_VALIDATE_INT);
            $department = $student
                ? adminQuery($pdo, 'SELECT department_id FROM majors WHERE id = ? FOR UPDATE', [$assignment])->fetchColumn()
                : $assignment;
            if ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || strlen($email) > 150 || $number === '' || mb_strlen($number) > 30
                || !isset(($student ? $majors : $departments)[$assignment])) {
                throw new DomainException('Enter a valid name, email, University ID, and academic assignment.');
            }
            $values = [$name, $email, $number, $student ? $assignment : null, $department];
            if ($before) {
                adminQuery($pdo, 'UPDATE users SET full_name = ?, email = ?, student_number = ?, major_id = ?, department_id = ? WHERE id = ?',
                    [...$values, $id]);
            } else {
                $id = 0;
                $password = bin2hex(random_bytes(16));
                adminQuery($pdo, 'INSERT INTO users (full_name, email, student_number, major_id, department_id, role, password)
                    VALUES (?, ?, ?, ?, ?, ?, ?)', [...$values, $role, password_hash($password, PASSWORD_DEFAULT)]);
                $id = (int) $pdo->lastInsertId();
            }
        } elseif ($before && $action === 'reset') {
            $password = bin2hex(random_bytes(16));
            adminQuery($pdo, 'UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
        } else {
            throw new DomainException('Invalid account action.');
        }
        $after = adminQuery($pdo, "SELECT $columns FROM users WHERE id = ?", [$id])->fetch(PDO::FETCH_ASSOC);
        adminAudit($pdo, $action === 'save' ? ($before ? 'update' : 'create') : $action, 'users', $id, $before, $after);
        $pdo->commit();
        $_SESSION['admin_notice'] = isset($password)
            ? 'Temporary password. Share it securely: ' . $password
            : 'Account saved.';
        header('Location: ' . $url . '&id=' . $id, true, 303);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof DomainException) {
            $error = $exception->getMessage();
        } else {
            error_log($exception->getMessage());
            $error = $exception instanceof PDOException && $exception->getCode() === '23000'
                ? 'The University ID or email is already used, or the academic assignment is unavailable.'
                : 'The account could not be saved.';
        }
    }
}
header('Cache-Control: no-store');
$notice = $_SESSION['admin_notice'] ?? '';
unset($_SESSION['admin_notice']);

$search = trim(filter_input(INPUT_GET, 'q') ?? '');
$majorFilter = filter_input(INPUT_GET, 'major', FILTER_VALIDATE_INT) ?: null;
$departmentFilter = filter_input(INPUT_GET, 'department', FILTER_VALIDATE_INT) ?: null;
$term = '%' . $search . '%';
$rows = adminQuery($pdo, 'SELECT u.id, u.full_name, u.email, u.student_number, u.is_active,
    d.department_name, m.major_name FROM users u LEFT JOIN majors m ON m.id = u.major_id
    LEFT JOIN departments d ON d.id = COALESCE(m.department_id, u.department_id)
    WHERE u.role = ? AND (u.full_name LIKE ? OR u.email LIKE ? OR u.student_number LIKE ?)
    AND (? IS NULL OR d.id = ?) AND (? IS NULL OR m.id = ?) ORDER BY u.full_name',
    [$role, $term, $term, $student ? $term : '', $departmentFilter, $departmentFilter, $student ? $majorFilter : null, $majorFilter])->fetchAll(PDO::FETCH_ASSOC);

$details = [];
if ($record && $student) {
    $details = adminQuery($pdo, 'SELECT c.course_code, s.section_number, s.semester, s.academic_year, g.final_mark,
        g.letter_grade, (SELECT COUNT(*) FROM attendance a JOIN class_sessions cs ON cs.id = a.session_id
        WHERE a.student_id = e.student_id AND cs.section_id = s.id AND a.status = \'absent\') AS absences
        FROM enrollments e JOIN course_sections s ON s.id = e.section_id JOIN courses c ON c.id = e.course_id
        LEFT JOIN grades g ON g.enrollment_id = e.id WHERE e.student_id = ? ORDER BY s.academic_year DESC, s.semester',
        [$id])->fetchAll(PDO::FETCH_ASSOC);
} elseif ($record) {
    $details = adminQuery($pdo, 'SELECT c.course_code, s.section_number, s.semester, s.academic_year
        FROM course_sections s JOIN courses c ON c.id = s.course_id WHERE s.doctor_id = ?
        ORDER BY s.academic_year DESC, s.semester', [$id])->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= adminEscape($title) ?> - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
    <script src="js/admin.js" defer></script>
</head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome admin-page-heading">
        <div class="student-welcome-content"><h1><?= adminEscape($title) ?></h1></div>
    </section>
    <?php if ($error): ?><p role="alert"><?= adminEscape($error) ?></p><?php endif ?>
    <?php if ($notice): ?><p role="status"><?= adminEscape($notice) ?></p><?php endif ?>
    <section class="admin-panel">
        <h2><?= $record ? 'Edit account' : 'Add account' ?></h2>
        <form method="post" action="<?= adminEscape($url . ($id ? '&id=' . $id : '')) ?>">
            <input type="hidden" name="csrf" value="<?= adminEscape(portalToken()) ?>">
            <label>Full name <input name="full_name" maxlength="100" required value="<?= adminEscape($record['full_name'] ?? '') ?>"></label>
            <label>Email <input name="email" type="email" maxlength="150" required value="<?= adminEscape($record['email'] ?? '') ?>"></label>
            <label>University ID <input name="student_number" maxlength="30" required value="<?= adminEscape($record['student_number'] ?? '') ?>"></label>
            <label><?= $student ? 'Major' : 'Department' ?>
                <select name="assignment" required>
                    <option value="">Select</option>
                    <?php foreach (($student ? $majors : $departments) as $key => $name): ?>
                        <option value="<?= (int) $key ?>" <?= (int) ($record[$student ? 'major_id' : 'department_id'] ?? 0) === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <button type="submit" class="admin-button">Save</button>
            <?php if ($record): ?>
                <button type="submit" name="action" value="status" formnovalidate data-confirm="Change this account’s status?"><?= $record['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                <button type="submit" name="action" value="reset" formnovalidate data-confirm="Reset this account’s password?">Reset password</button>
                <a href="<?= adminEscape($url) ?>">Add another account</a>
            <?php endif ?>
        </form>
    </section>
    <?php if ($record): ?>
        <section class="admin-panel">
            <h2><?= $student ? 'Enrollment, grade, and absence history' : 'Assigned sections' ?></h2>
            <?php if (!$details): ?><p>No records.</p><?php else: ?>
                <div class="admin-table"><table>
                    <thead><tr><?php foreach (array_keys($details[0]) as $column): ?><th scope="col"><?= adminEscape(ucfirst(str_replace('_', ' ', $column))) ?></th><?php endforeach ?></tr></thead>
                    <tbody><?php foreach ($details as $detail): ?><tr><?php foreach ($detail as $value): ?><td><?= adminEscape($value ?? 'Pending') ?></td><?php endforeach ?></tr><?php endforeach ?></tbody>
                </table></div>
            <?php endif ?>
        </section>
    <?php endif ?>
    <section class="admin-panel">
        <h2>Accounts</h2>
        <form method="get">
            <input type="hidden" name="role" value="<?= adminEscape($role) ?>">
            <label>Search <input name="q" value="<?= adminEscape($search) ?>"></label>
            <?php foreach (['department' => [$departments, $departmentFilter], ...($student ? ['major' => [$majors, $majorFilter]] : [])] as $filter => [$options, $selected]): ?>
                <label><?= adminEscape(ucfirst($filter)) ?> <select name="<?= adminEscape($filter) ?>"><option value="">All</option>
                    <?php foreach ($options as $key => $name): ?><option value="<?= (int) $key ?>" <?= $selected === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option><?php endforeach ?>
                </select></label>
            <?php endforeach ?>
            <button type="submit" class="admin-button">Filter</button>
        </form>
        <?php if (!$rows): ?><p>No matching accounts.</p><?php else: ?>
            <div class="admin-table"><table>
                <thead><tr><th>Name</th><th>Email</th><th>University ID</th><th>Department</th><?php if ($student): ?><th>Major</th><?php endif ?><th>Status</th></tr></thead>
                <tbody><?php foreach ($rows as $row): ?>
                    <tr>
                        <td><a href="<?= adminEscape($url . '&id=' . $row['id']) ?>"><?= adminEscape($row['full_name']) ?></a></td>
                        <td><?= adminEscape($row['email']) ?></td><td><?= adminEscape($row['student_number']) ?></td>
                        <td><?= adminEscape($row['department_name'] ?? 'Unassigned') ?></td>
                        <?php if ($student): ?><td><?= adminEscape($row['major_name'] ?? 'Unassigned') ?></td><?php endif ?>
                        <td><?= $row['is_active'] ? 'Active' : 'Inactive' ?></td>
                    </tr>
                <?php endforeach ?></tbody>
            </table></div>
        <?php endif ?>
    </section>
</main>
</body>
</html>
