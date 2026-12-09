<?php
require_once __DIR__ . '/config/admin-tools.php';

$role = $_GET['role'] ?? 'student';
if (!in_array($role, ['student', 'doctor'], true)) {
    http_response_code(404);
    exit;
}
$student = $role === 'student';
$title = $student ? 'Manage Students' : 'Manage Instructors';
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
        if ($before && $action === 'delete') {
            // Block deletion even when a foreign key would cascade.
            $references = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
                AND REFERENCED_TABLE_NAME = 'users' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($references as $reference) {
                $table = '`' . str_replace('`', '``', $reference['TABLE_NAME']) . '`';
                $column = '`' . str_replace('`', '``', $reference['COLUMN_NAME']) . '`';
                if (adminQuery($pdo, "SELECT 1 FROM $table WHERE $column = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
                    throw new DomainException('This account has linked records and cannot be deleted. Deactivate the account instead.');
                }
            }
            foreach ($student ? ['enrollments', 'attendance', 'submissions'] : ['course_sections'] as $table) {
                $ownerColumn = $student ? 'student_id' : 'doctor_id';
                if (adminQuery($pdo, "SELECT 1 FROM `$table` WHERE `$ownerColumn` = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
                    throw new DomainException('This account has academic records and cannot be deleted. Deactivate the account instead.');
                }
            }
            adminQuery($pdo, 'DELETE FROM users WHERE id = ? AND role = ?', [$id, $role]);
            adminAudit($pdo, 'delete', 'users', $id, $before, null);
            $pdo->commit();
            $_SESSION['admin_notice'] = $student ? 'Student account deleted.' : 'Instructor account deleted.';
            header('Location: ' . $url, true, 303);
            exit;
        } elseif ($before && $action === 'status') {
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
        if (($action ?? '') === 'delete') { $record = null; $id = 0; }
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
$faculties = $pdo->query('SELECT id, faculty_name FROM faculties ORDER BY faculty_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$facultyFilter = filter_input(INPUT_GET, 'faculty', FILTER_VALIDATE_INT) ?: null;
$majorFilter = $student ? (filter_input(INPUT_GET, 'major', FILTER_VALIDATE_INT) ?: null) : null;
$departmentFilter = filter_input(INPUT_GET, 'department', FILTER_VALIDATE_INT) ?: null;
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, ['0', '1'], true)) { $statusFilter = ''; }
$term = '%' . $search . '%';
$conditions = ['u.role = ?', '(u.full_name LIKE ? OR u.email LIKE ? OR u.student_number LIKE ?)'];
$params = [$role, $term, $term, $term];
foreach (['f.id' => $facultyFilter, 'd.id' => $departmentFilter, 'm.id' => $majorFilter] as $column => $value) {
    if ($value !== null) { $conditions[] = "$column = ?"; $params[] = $value; }
}
if ($statusFilter !== '') { $conditions[] = 'u.is_active = ?'; $params[] = (int) $statusFilter; }
$rows = adminQuery($pdo, 'SELECT u.id, u.full_name, u.email, u.student_number, u.is_active,
    d.department_name, m.major_name, f.faculty_name FROM users u LEFT JOIN majors m ON m.id = u.major_id
    LEFT JOIN departments d ON d.id = COALESCE(m.department_id, u.department_id)
    LEFT JOIN faculties f ON f.id = COALESCE(m.faculty_id, d.faculty_id)
    WHERE ' . implode(' AND ', $conditions) . ' ORDER BY u.full_name, u.id', $params)->fetchAll(PDO::FETCH_ASSOC);

$details = [];
$historyYears = [];
$historySemesters = [];
$historyYear = filter_input(INPUT_GET, 'history_year') ?? '';
$historySemester = filter_input(INPUT_GET, 'history_semester') ?? '';
if ($record && $student) {
    $details = adminQuery($pdo, 'SELECT c.course_code, c.course_name, c.credit_hours, s.section_number, s.semester, s.academic_year, g.final_mark,
        g.letter_grade, (SELECT COUNT(*) FROM attendance a JOIN class_sessions cs ON cs.id = a.session_id
        WHERE a.student_id = e.student_id AND cs.section_id = s.id AND a.status = \'absent\') AS absences
        FROM enrollments e JOIN course_sections s ON s.id = e.section_id JOIN courses c ON c.id = e.course_id
        LEFT JOIN grades g ON g.enrollment_id = e.id WHERE e.student_id = ? ORDER BY s.academic_year DESC, s.semester, c.course_name',
        [$id])->fetchAll(PDO::FETCH_ASSOC);
    $historyYears = $pdo->query('SELECT DISTINCT academic_year FROM academic_semesters ORDER BY academic_year DESC')->fetchAll(PDO::FETCH_COLUMN);
    $historyYears = array_values(array_unique(array_merge($historyYears, array_column($details, 'academic_year'))));
    rsort($historyYears, SORT_STRING);
    $historySemesters = ['First', 'Second', 'Summer'];
    $details = array_values(array_filter($details, static function ($row) use ($historyYear, $historySemester) {
        return ($historyYear === '' || $row['academic_year'] === $historyYear)
            && ($historySemester === '' || $row['semester'] === $historySemester);
    }));
} elseif ($record) {
    $details = adminQuery($pdo, 'SELECT c.course_code, c.course_name, s.section_number, s.semester, s.academic_year
        FROM course_sections s JOIN courses c ON c.id = s.course_id WHERE s.doctor_id = ?
        ORDER BY s.academic_year DESC, s.semester, c.course_name', [$id])->fetchAll(PDO::FETCH_ASSOC);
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
    <style>
    .admin-portal .admin-panel button.account-deactivate { background:#dc2626; color:white; border-color:#dc2626; }
    .admin-portal .admin-panel button.account-activate { background:#15803d; color:white; border-color:#15803d; }
    .admin-portal .admin-panel button.account-deactivate:hover { background:#b91c1c; }
    .admin-portal .admin-panel button.account-activate:hover { background:#166534; }
    .admin-portal .admin-panel button.account-delete { background:#dc2626; color:white; border:1px solid #dc2626; padding:7px 12px; border-radius:6px; cursor:pointer; }
    .admin-portal .admin-panel button.account-delete:hover { background:#b91c1c; }
    .admin-portal .account-actions { display:flex; align-items:center; gap:10px; flex-wrap:nowrap; white-space:nowrap; }
    .admin-portal .admin-panel form.account-delete-form { display:inline-flex; flex:0 0 auto; width:auto; min-width:0; margin:0; padding:0; gap:0; }
    .account-back { display:inline-flex; align-items:center; gap:8px; color:#173b70; font-weight:700; text-decoration:none; margin:0 0 16px; }
    .account-back:hover { text-decoration:underline; }
    .academic-page-title { display:flex; align-items:center; gap:16px; }
    .academic-page-icon { display:inline-flex; align-items:center; justify-content:center; width:65px; height:65px; flex-shrink:0; border-radius:18px; background:rgba(255,255,255,.2); font-size:34px; }
    .academic-page-title h1 { margin:0; }
    .admin-portal .academic-page-label { display:block; color:#fff; font-size:12px; font-weight:600; letter-spacing:1.5px; margin-bottom:6px; }
    .admin-portal .account-heading { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; width:100%; }
    .admin-portal .account-heading .account-back { margin:0; color:white; border:1px solid rgba(255,255,255,.65); border-radius:8px; padding:10px 16px; background:rgba(255,255,255,.12); white-space:nowrap; }
    .account-active { color:#15803d; font-weight:700; }
    .account-inactive { color:#b91c1c; font-weight:700; }
    </style>
</head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome admin-page-heading">
        <div class="student-welcome-content account-heading">
            <div class="academic-page-title">
                <span class="academic-page-icon" aria-hidden="true"><?= $student ? '🎓' : '👨‍🏫' ?></span>
                <div><span class="academic-page-label">ADMIN PORTAL</span><h1><?= adminEscape($title) ?></h1></div>
            </div>
            <?php if ($record): ?>
                <a class="account-back" href="<?= adminEscape($url) ?>">&#8592; <?= $student ? 'Back to Students' : 'Back to Instructors' ?></a>
            <?php endif ?>
        </div>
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
                <button type="submit" class="<?= $record['is_active'] ? 'account-deactivate' : 'account-activate' ?>" name="action" value="status" formnovalidate data-confirm="Change this account’s status?"><?= $record['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                <button type="submit" name="action" value="reset" formnovalidate data-confirm="Reset this account’s password?">Reset password</button>
                <a href="<?= adminEscape($url) ?>">Cancel</a>
            <?php endif ?>
        </form>
    </section>
    <?php if ($record): ?>
        <section class="admin-panel">
            <h2><?= $student ? 'Enrollment, grade, and absence history' : 'Assigned sections' ?></h2>
            <?php if ($student): ?>
                <form method="get">
                    <input type="hidden" name="role" value="student">
                    <input type="hidden" name="id" value="<?= (int) $id ?>">
                    <?php foreach (['history_year' => ['Academic year', $historyYears, $historyYear], 'history_semester' => ['Semester', $historySemesters, $historySemester]] as $key => [$label, $options, $selected]): ?>
                        <label><?= adminEscape($label) ?><select name="<?= adminEscape($key) ?>"><option value="">All</option>
                            <?php foreach ($options as $option): ?><option value="<?= adminEscape($option) ?>" <?= $selected === $option ? 'selected' : '' ?>><?= adminEscape($option) ?></option><?php endforeach ?>
                        </select></label>
                    <?php endforeach ?>
                    <button type="submit" class="admin-button">Filter history</button>
                    <a href="<?= adminEscape($url . '&id=' . $id) ?>">Clear history filters</a>
                </form>
                <p>Displayed enrolled credit hours: <?= (int) array_sum(array_column($details, 'credit_hours')) ?></p>
            <?php endif ?>
            <?php if (!$details): ?><p>No records.</p><?php else: ?>
                <div class="admin-table"><table>
                    <thead><tr><?php foreach (array_keys($details[0]) as $column): ?><th scope="col"><?= adminEscape(ucfirst(str_replace('_', ' ', $column))) ?></th><?php endforeach ?></tr></thead>
                    <tbody><?php foreach ($details as $detail): ?><tr><?php foreach ($detail as $value): ?><td><?= adminEscape($value ?? 'Pending') ?></td><?php endforeach ?></tr><?php endforeach ?></tbody>
                </table></div>
            <?php endif ?>
        </section>
    <?php endif ?>
    <?php if (!$record): ?>
    <section class="admin-panel">
        <h2><?= $student ? 'Students List' : 'Instructors List' ?></h2>
        <form method="get">
            <input type="hidden" name="role" value="<?= adminEscape($role) ?>">
            <label>Search <input name="q" value="<?= adminEscape($search) ?>"></label>
            <?php foreach (['faculty' => [$faculties, $facultyFilter], 'department' => [$departments, $departmentFilter], ...($student ? ['major' => [$majors, $majorFilter]] : [])] as $filter => [$options, $selected]): ?>
                <label><?= adminEscape(ucfirst($filter)) ?> <select name="<?= adminEscape($filter) ?>"><option value="">All</option>
                    <?php foreach ($options as $key => $name): ?><option value="<?= (int) $key ?>" <?= $selected === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option><?php endforeach ?>
                </select></label>
            <?php endforeach ?>
            <label>Status <select name="status">
                <option value="">All</option>
                <option value="1" <?= $statusFilter === '1' ? 'selected' : '' ?>>Active</option>
                <option value="0" <?= $statusFilter === '0' ? 'selected' : '' ?>>Inactive</option>
            </select></label>
            <button type="submit" class="admin-button">Filter</button>
            <a href="<?= adminEscape($url) ?>">Clear filters</a>
        </form>
        <p>Displayed <?= $student ? 'students' : 'instructors' ?>: <?= count($rows) ?></p>
        <?php if (!$rows): ?><p>No matching accounts.</p><?php else: ?>
            <div class="admin-table"><table>
                <thead><tr><th>Name</th><th>Email</th><th>University ID</th><th>Faculty</th><th>Department</th><?php if ($student): ?><th>Major</th><?php endif ?><th>Status</th><th>Actions</th></tr></thead>
                <tbody><?php foreach ($rows as $row): ?>
                    <tr>
                        <td><a href="<?= adminEscape($url . '&id=' . $row['id']) ?>"><?= adminEscape($row['full_name']) ?></a></td>
                        <td><?= adminEscape($row['email']) ?></td><td><?= adminEscape($row['student_number']) ?></td>
                        <td><?= adminEscape($row['faculty_name'] ?? 'Unassigned') ?></td>
                        <td><?= adminEscape($row['department_name'] ?? 'Unassigned') ?></td>
                        <?php if ($student): ?><td><?= adminEscape($row['major_name'] ?? 'Unassigned') ?></td><?php endif ?>
                        <td><span class="<?= $row['is_active'] ? 'account-active' : 'account-inactive' ?>"><?= $row['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                        <td><div class="account-actions">
                            <a href="<?= adminEscape($url . '&id=' . $row['id']) ?>">View or edit</a>
                                <form class="account-delete-form" method="post" action="<?= adminEscape($url . '&id=' . $row['id']) ?>">
                                    <input type="hidden" name="csrf" value="<?= adminEscape(portalToken()) ?>">
                                    <button class="account-delete" style="background:#dc2626;color:white;display:inline-block" type="submit" name="action" value="delete" data-confirm="Permanently delete this account? This cannot be undone.">Delete</button>
                                </form>
                        </div></td>
                    </tr>
                <?php endforeach ?></tbody>
            </table></div>
        <?php endif ?>
    </section>
    <?php endif ?>
</main>
</body>
</html>
