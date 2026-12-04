<?php
require_once __DIR__ . '/config/admin-tools.php';

$faculties = $pdo->query('SELECT id, faculty_name AS label FROM faculties ORDER BY faculty_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$departments = $pdo->query('SELECT id, department_name FROM departments ORDER BY department_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$majors = $pdo->query('SELECT id, major_name FROM majors ORDER BY major_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$courses = $pdo->query("SELECT id, CONCAT(course_code, ' — ', course_name) FROM courses ORDER BY course_code")->fetchAll(PDO::FETCH_KEY_PAIR);

$pages = [
    'departments' => ['Departments', ['department_name' => ['Department name', 100], 'faculty_id' => ['Faculty', $faculties]]],
    'majors' => ['Majors', ['major_name' => ['Major name', 100], 'department_id' => ['Department', $departments]]],
    'courses' => ['Courses', ['course_code' => ['Course code', 20], 'course_name' => ['Course name', 150],
        'credit_hours' => ['Credit hours', [1, 2, 3, 4, 5, 6, 7, 8, 9, 10], true]]],
    'major_courses' => ['Study Plans', ['major_id' => ['Major', $majors], 'course_id' => ['Course', $courses],
        'study_year' => ['Recommended year', [1, 2, 3, 4, 5, 6, 7], true],
        'suggested_semester' => ['Recommended semester', [1, 2, 3], true]]],
];

$table = $_GET['view'] ?? 'departments';
if (!is_string($table) || !isset($pages[$table])) {
    http_response_code(404);
    exit;
}
[$title, $fields] = $pages[$table];
$major = filter_input(INPUT_GET, 'major', FILTER_VALIDATE_INT) ?: 0;
$url = 'admin-academics.php?view=' . $table . ($major ? '&major=' . $major : '');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$record = $id ? adminQuery($pdo, "SELECT * FROM $table WHERE id = ?", [$id])->fetch(PDO::FETCH_ASSOC) : null;
if ($id && !$record) {
    http_response_code(404);
    exit('Record unavailable.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireToken();
    try {
        $pdo->beginTransaction();
        $before = $id ? adminQuery($pdo, "SELECT * FROM $table WHERE id = ? FOR UPDATE", [$id])->fetch(PDO::FETCH_ASSOC) : null;
        if ($id && !$before) {
            throw new DomainException('Record unavailable.');
        }

        if (($_POST['action'] ?? '') === 'remove' && $table === 'major_courses' && $before) {
            $used = adminQuery($pdo, 'SELECT 1 FROM enrollments e JOIN users u ON u.id = e.student_id
                WHERE u.major_id = ? AND e.course_id = ? LIMIT 1', [$before['major_id'], $before['course_id']]);
            if ($used->fetchColumn()) {
                throw new DomainException('Students in this major already have enrollment history for this course.');
            }
            adminQuery($pdo, 'DELETE FROM major_courses WHERE id = ?', [$id]);
            adminAudit($pdo, 'remove', $table, $id, $before, null);
        } else {
            $values = [];
            foreach ($fields as $column => [$label, $options]) {
                $input = $_POST[$column] ?? '';
                $input = is_string($input) ? trim($input) : '';
                if (is_array($options)) {
                    $number = filter_var($input, FILTER_VALIDATE_INT);
                    $valid = $number !== false && (!empty($fields[$column][2])
                        ? in_array($number, $options, true) : isset($options[$number]));
                } else {
                    $valid = $input !== '' && mb_strlen($input) <= $options;
                }
                if (!$valid) {
                    throw new DomainException('Enter a valid value for ' . $label . '.');
                }
                $values[$column] = $input;
            }

            if ($table === 'majors') {
                $values['faculty_id'] = adminQuery($pdo, 'SELECT faculty_id FROM departments WHERE id = ? FOR UPDATE',
                    [$values['department_id']])->fetchColumn();
                if ($values['faculty_id'] === false) {
                    throw new DomainException('Select an existing department.');
                }
            }
            if ($table === 'departments' && $before && (int) $before['faculty_id'] !== (int) $values['faculty_id']
                && adminQuery($pdo, 'SELECT 1 FROM majors WHERE department_id = ? LIMIT 1', [$id])->fetchColumn()) {
                throw new DomainException('Reassign this department’s majors before changing its faculty.');
            }
            if ($table === 'major_courses' && $before
                && ((int) $before['major_id'] !== (int) $values['major_id'] || (int) $before['course_id'] !== (int) $values['course_id'])) {
                throw new DomainException('An existing study plan entry can only change its recommended year and semester.');
            }

            $columns = array_keys($values);
            if ($id) {
                $assignments = implode(', ', array_map(static function ($column) { return "$column = ?"; }, $columns));
                adminQuery($pdo, "UPDATE $table SET $assignments WHERE id = ?", [...array_values($values), $id]);
            } else {
                $names = implode(', ', $columns);
                $slots = implode(', ', array_fill(0, count($columns), '?'));
                adminQuery($pdo, "INSERT INTO $table ($names) VALUES ($slots)", array_values($values));
            }
            $savedId = $id ?: (int) $pdo->lastInsertId();
            $after = adminQuery($pdo, "SELECT * FROM $table WHERE id = ?", [$savedId])->fetch(PDO::FETCH_ASSOC);
            adminAudit($pdo, $id ? 'update' : 'create', $table, $savedId, $before, $after);
        }
        $pdo->commit();
        $_SESSION['admin_notice'] = 'Changes saved.';
        header('Location: ' . $url, true, 303);
        exit;
    } catch (DomainException $exception) {
        $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());
        $error = $exception instanceof PDOException && $exception->getCode() === '23000'
            ? 'The record duplicates an existing entry or references an unavailable item.'
            : 'The change could not be saved.';
    }
}

$search = trim(filter_input(INPUT_GET, 'q') ?? '');
$faculty = filter_input(INPUT_GET, 'faculty', FILTER_VALIDATE_INT) ?: 0;
$params = [];
$where = [];
$searchColumns = [
    'departments' => ['department_name'], 'majors' => ['major_name'],
    'courses' => ['course_code', 'course_name'], 'major_courses' => ['c.course_code', 'c.course_name'],
][$table];
if ($search !== '') {
    $where[] = '(' . implode(' OR ', array_map(static function ($column) { return "$column LIKE ?"; }, $searchColumns)) . ')';
    $params = array_fill(0, count($searchColumns), '%' . $search . '%');
}
if ($faculty && in_array($table, ['departments', 'majors'], true)) {
    $where[] = 'faculty_id = ?';
    $params[] = $faculty;
}
if ($major && $table === 'major_courses') {
    $where[] = 't.major_id = ?';
    $params[] = $major;
}
$query = "SELECT t.* FROM $table t";
if ($table === 'major_courses') {
    $query .= ' JOIN courses c ON c.id = t.course_id';
}
$rows = adminQuery($pdo, $query . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY t.id', $params)->fetchAll(PDO::FETCH_ASSOC);
$credits = $table === 'major_courses' && $major
    ? adminQuery($pdo, 'SELECT COALESCE(SUM(c.credit_hours), 0) FROM major_courses m JOIN courses c ON c.id = m.course_id WHERE m.major_id = ?', [$major])->fetchColumn()
    : null;

$details = [];
if ($record && in_array($table, ['departments', 'majors'], true)) {
    $column = $table === 'majors' ? 'major_id' : 'department_id';
    $details = adminQuery($pdo, "SELECT full_name AS Name, email AS Email FROM users WHERE $column = ? AND role = ? ORDER BY full_name",
        [$id, $table === 'majors' ? 'student' : 'doctor'])->fetchAll(PDO::FETCH_ASSOC);
} elseif ($record && $table === 'courses') {
    $details = adminQuery($pdo, 'SELECT s.section_number AS Section, s.semester AS Semester, s.academic_year AS AcademicYear,
        u.full_name AS Instructor FROM course_sections s LEFT JOIN users u ON u.id = s.doctor_id WHERE s.course_id = ?
        ORDER BY s.academic_year DESC, s.semester, s.section_number', [$id])->fetchAll(PDO::FETCH_ASSOC);
}
$notice = $_SESSION['admin_notice'] ?? '';
unset($_SESSION['admin_notice']);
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
    <nav class="admin-tools-nav" aria-label="Academic management">
        <?php foreach ($pages as $key => [$name]): ?>
            <a class="admin-button" href="?view=<?= adminEscape($key) ?>" <?= $key === $table ? 'aria-current="page"' : '' ?>><?= adminEscape($name) ?></a>
        <?php endforeach ?>
    </nav>
    <?php if ($error): ?><p role="alert"><?= adminEscape($error) ?></p><?php endif ?>
    <?php if ($notice): ?><p role="status"><?= adminEscape($notice) ?></p><?php endif ?>
    <section class="admin-panel">
        <h2><?= $id ? 'Edit record' : 'Add record' ?></h2>
        <form method="post" action="<?= adminEscape($url . ($id ? '&id=' . $id : '')) ?>">
            <input type="hidden" name="csrf" value="<?= adminEscape(portalToken()) ?>">
            <?php foreach ($fields as $key => [$label, $options]): ?>
                <?php $value = $record[$key] ?? ($key === 'major_id' ? $major : ''); ?>
                <label><?= adminEscape($label) ?>
                    <?php if (is_array($options)): ?>
                        <select name="<?= adminEscape($key) ?>" required>
                            <option value="">Select</option>
                            <?php foreach ($options as $optionId => $option): ?>
                                <?php $optionValue = empty($fields[$key][2]) ? $optionId : $option; ?>
                                <option value="<?= adminEscape($optionValue) ?>" <?= (string) $value === (string) $optionValue ? 'selected' : '' ?>><?= adminEscape($option) ?></option>
                            <?php endforeach ?>
                        </select>
                    <?php else: ?>
                        <input name="<?= adminEscape($key) ?>" maxlength="<?= (int) $options ?>" value="<?= adminEscape($value) ?>" required>
                    <?php endif ?>
                </label>
            <?php endforeach ?>
            <button class="admin-button" type="submit">Save</button>
            <?php if ($id): ?><a href="<?= adminEscape($url) ?>">Cancel</a><?php endif ?>
            <?php if ($id && $table === 'major_courses'): ?>
                <button type="submit" name="action" value="remove" formnovalidate data-confirm="Remove this course from the study plan?">Remove from plan</button>
            <?php endif ?>
        </form>
    </section>
    <?php if ($details): ?>
        <section class="admin-panel">
            <h2><?= ['departments' => 'Doctors', 'majors' => 'Students', 'courses' => 'Section offerings'][$table] ?></h2>
            <div class="admin-table">
                <table>
                    <thead><tr><?php foreach (array_keys($details[0]) as $key): ?><th scope="col"><?= adminEscape($key === 'AcademicYear' ? 'Academic year' : $key) ?></th><?php endforeach ?></tr></thead>
                    <tbody>
                        <?php foreach ($details as $detail): ?>
                            <tr><?php foreach ($detail as $value): ?><td><?= adminEscape($value ?? 'Unassigned') ?></td><?php endforeach ?></tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif ?>
    <section class="admin-panel">
        <h2>Records</h2>
        <form method="get">
            <input type="hidden" name="view" value="<?= adminEscape($table) ?>">
            <label>Search <input name="q" value="<?= adminEscape($search) ?>"></label>
            <?php if (in_array($table, ['majors', 'departments'], true)): ?>
                <label>Faculty <select name="faculty">
                    <option value="">All faculties</option>
                    <?php foreach ($faculties as $key => $name): ?><option value="<?= (int) $key ?>" <?= $faculty === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option><?php endforeach ?>
                </select></label>
            <?php elseif ($table === 'major_courses'): ?>
                <label>Major <select name="major">
                    <option value="">All majors</option>
                    <?php foreach ($majors as $key => $name): ?><option value="<?= (int) $key ?>" <?= $major === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option><?php endforeach ?>
                </select></label>
            <?php endif ?>
            <button class="admin-button" type="submit">Filter</button>
        </form>
        <?php if ($credits !== null): ?><p>Total required credit hours: <?= (int) $credits ?></p><?php endif ?>
        <?php if (!$rows): ?><p>No matching records.</p><?php else: ?>
            <div class="admin-table">
                <table>
                    <thead><tr>
                        <?php foreach ($fields as [$label]): ?><th scope="col"><?= adminEscape($label) ?></th><?php endforeach ?>
                        <th scope="col">Actions</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <?php foreach ($fields as $key => [$label, $options]): ?>
                                <?php $value = is_array($options) && empty($fields[$key][2]) ? ($options[$row[$key]] ?? 'Unassigned') : $row[$key]; ?>
                                <td><?= adminEscape($value) ?></td>
                            <?php endforeach ?>
                            <td><a href="<?= adminEscape($url . '&id=' . $row['id']) ?>">View or edit</a></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </section>
</main>
</body>
</html>
