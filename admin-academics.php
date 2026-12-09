<?php
require_once __DIR__ . '/config/admin-tools.php';

$faculties = $pdo->query(
    'SELECT id, faculty_name AS label FROM faculties ORDER BY faculty_name'
)->fetchAll(PDO::FETCH_KEY_PAIR);

$departments = $pdo->query(
    'SELECT id, department_name FROM departments ORDER BY department_name'
)->fetchAll(PDO::FETCH_KEY_PAIR);

$majors = $pdo->query(
    'SELECT id, major_name FROM majors ORDER BY major_name'
)->fetchAll(PDO::FETCH_KEY_PAIR);

$courses = $pdo->query(
    "SELECT id, CONCAT(course_code, ' — ', course_name)
    FROM courses ORDER BY course_name ASC, course_code ASC"

)->fetchAll(PDO::FETCH_KEY_PAIR);

$pages = [
    'departments' => [
        'Departments',
        [
            'department_name' => ['Department name', 100],
            'faculty_id' => ['Faculty', $faculties]
        ]
    ],

    'majors' => [
        'Majors',
        [
            'major_name' => ['Major name', 100],
            'department_id' => ['Department', $departments]
        ]
    ],

    'courses' => [
        'Courses',
        [
            'course_code' => ['Course code', 20],
            'course_name' => ['Course name', 150],
            'credit_hours' => [
                'Credit hours',
                [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
                true
            ]
        ]
    ],

    'major_courses' => [
        'Study Plans',
        [
            'major_id' => ['Major', $majors],
            'course_id' => ['Course', $courses],
            'study_year' => [
                'Recommended year',
                [1, 2, 3, 4, 5, 6, 7],
                true
            ],
            'suggested_semester' => [
                'Recommended semester',
                [1, 2, 3],
                true
            ]
        ]
    ]
];

$pageIcons = [
    'departments' => '🏛️',
    'majors' => '📖',
    'courses' => '📚',
    'major_courses' => '📋'
];

$singularTitles = [
    'departments' => 'Department',
    'majors' => 'Major',
    'courses' => 'Course',
    'major_courses' => 'Study Plan Entry'
];

$table = $_GET['view'] ?? 'departments';

if (!is_string($table) || !isset($pages[$table])) {
    http_response_code(404);
    exit;
}

[$title, $fields] = $pages[$table];

$major = filter_input(
    INPUT_GET,
    'major',
    FILTER_VALIDATE_INT
) ?: 0;

$url = 'admin-academics.php?view=' . $table
    . ($major ? '&major=' . $major : '');
if (in_array($table, ['courses', 'major_courses'], true)) {
    foreach (['faculty', 'year', 'semester', 'q'] as $filter) {
        if (isset($_GET[$filter]) && is_string($_GET[$filter]) && $_GET[$filter] !== '') {
            $url .= '&' . $filter . '=' . rawurlencode($_GET[$filter]);
        }
    }
}

$id = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
) ?: 0;

$record = $id
    ? adminQuery(
        $pdo,
        "SELECT * FROM $table WHERE id = ?",
        [$id]
    )->fetch(PDO::FETCH_ASSOC)
    : null;

if ($id && !$record) {
    http_response_code(404);
    exit('Record unavailable.');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    adminRequireToken();

    try {

        $pdo->beginTransaction();

        $before = $id
            ? adminQuery(
                $pdo,
                "SELECT * FROM $table WHERE id = ? FOR UPDATE",
                [$id]
            )->fetch(PDO::FETCH_ASSOC)
            : null;

        if ($id && !$before) {
            throw new DomainException('Record unavailable.');
        }

        $action = $_POST['action'] ?? 'save';

        if (!in_array($action, ['save', 'delete', 'remove'], true)) {
            throw new DomainException('Invalid action.');
        }

        if ($action === 'delete') {
            if (!in_array($table, ['departments', 'majors', 'courses'], true) || !$before) {
                throw new DomainException('This record cannot be deleted.');
            }
            $entity = strtolower($singularTitles[$table]);
            $dependencies = [
                'departments' => [['majors', 'department_id', 'linked majors'], ['users', 'department_id', 'linked users']],
                'majors' => [['users', 'major_id', 'linked students or users'], ['major_courses', 'major_id', 'a linked study plan']],
                'courses' => [['major_courses', 'course_id', 'linked study plans'], ['course_sections', 'course_id', 'linked sections'], ['enrollments', 'course_id', 'enrollment history']]
            ][$table];
            foreach ($dependencies as [$dependencyTable, $column, $reason]) {
                if (adminQuery($pdo, "SELECT 1 FROM `$dependencyTable` WHERE `$column` = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
                    throw new DomainException("Cannot delete this $entity because it has $reason.");
                }
            }
            $references = adminQuery($pdo,
                "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
                 AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = 'id'", [$table]
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($references as $reference) {
                $referenceTable = $reference['TABLE_NAME'];
                $referenceColumn = $reference['COLUMN_NAME'];
                if (!preg_match('/^[a-zA-Z0-9_]+$/', $referenceTable) || !preg_match('/^[a-zA-Z0-9_]+$/', $referenceColumn)) {
                    throw new DomainException('Record dependencies could not be verified.');
                }
                if (adminQuery($pdo, "SELECT 1 FROM `$referenceTable` WHERE `$referenceColumn` = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
                    throw new DomainException("Cannot delete this $entity because it has linked records.");
                }
            }
            adminQuery($pdo, "DELETE FROM `$table` WHERE id = ?", [$id]);
            adminAudit($pdo, 'delete', $table, $id, $before, null);
            $successMessage = ucfirst($entity) . ' deleted successfully.';

        } elseif ($action === 'remove') {

            if ($table !== 'major_courses' || !$before) {
                throw new DomainException(
                    'This record cannot be removed.'
                );
            }

            $used = adminQuery(
                $pdo,
                'SELECT 1
                 FROM enrollments e
                 JOIN users u ON u.id = e.student_id
                 WHERE u.major_id = ?
                 AND e.course_id = ?
                 LIMIT 1',
                [
                    $before['major_id'],
                    $before['course_id']
                ]
            );

            if ($used->fetchColumn()) {
                throw new DomainException(
                    'Students in this major already have enrollment history for this course.'
                );
            }

            adminQuery(
                $pdo,
                'DELETE FROM major_courses WHERE id = ?',
                [$id]
            );

            adminAudit(
                $pdo,
                'remove',
                $table,
                $id,
                $before,
                null
            );

            $successMessage = 'Course removed from study plan.';

        } else {

            $values = [];

            foreach ($fields as $column => [$label, $options]) {

                $input = $_POST[$column] ?? '';

                $input = is_string($input)
                    ? trim($input)
                    : '';

                if (is_array($options)) {

                    $number = filter_var(
                        $input,
                        FILTER_VALIDATE_INT
                    );

                    $valid = $number !== false
                        && (
                            !empty($fields[$column][2])
                                ? in_array($number, $options, true)
                                : isset($options[$number])
                        );

                } else {

                    $valid = $input !== ''
                        && mb_strlen($input) <= $options;
                }

                if (!$valid) {
                    throw new DomainException(
                        'Enter a valid value for ' . $label . '.'
                    );
                }

                $values[$column] = $input;
            }

            if ($table === 'departments') {

                $duplicate = adminQuery(
                    $pdo,
                    'SELECT id FROM departments
                     WHERE department_name = ?
                     AND faculty_id = ?
                     AND id <> ?
                     LIMIT 1',
                    [
                        $values['department_name'],
                        $values['faculty_id'],
                        $id
                    ]
                )->fetchColumn();

                if ($duplicate) {
                    throw new DomainException(
                        'This department already exists in the selected faculty.'
                    );
                }
            }

            if ($table === 'courses' && adminQuery($pdo,
                'SELECT id FROM courses WHERE course_code = ? AND id <> ? LIMIT 1',
                [$values['course_code'], $id]
            )->fetchColumn()) {
                throw new DomainException('This course code already exists.');
            }

            if ($table === 'majors') {

                $values['faculty_id'] = adminQuery(
                    $pdo,
                    'SELECT faculty_id
                     FROM departments
                     WHERE id = ?
                     FOR UPDATE',
                    [$values['department_id']]
                )->fetchColumn();

                if ($values['faculty_id'] === false) {
                    throw new DomainException(
                        'Select an existing department.'
                    );
                }
            }

            if (
                $table === 'departments'
                && $before
                && (int) $before['faculty_id']
                    !== (int) $values['faculty_id']
                && adminQuery(
                    $pdo,
                    'SELECT 1 FROM majors
                     WHERE department_id = ?
                     LIMIT 1',
                    [$id]
                )->fetchColumn()
            ) {
                throw new DomainException(
                    'Reassign this department’s majors before changing its faculty.'
                );
            }

            if (
                $table === 'major_courses'
                && $before
                && (
                    (int) $before['major_id']
                        !== (int) $values['major_id']
                    ||
                    (int) $before['course_id']
                        !== (int) $values['course_id']
                )
            ) {
                throw new DomainException(
                    'An existing study plan entry can only change its recommended year and semester.'
                );
            }

            if ($table === 'major_courses' && adminQuery(
                $pdo,
                'SELECT id FROM major_courses WHERE major_id = ? AND course_id = ? AND id <> ? LIMIT 1',
                [$values['major_id'], $values['course_id'], $id]
            )->fetchColumn()) {
                throw new DomainException('This course already exists in the selected study plan.');
            }

            $columns = array_keys($values);

            if ($id) {

                $assignments = implode(
                    ', ',
                    array_map(
                        static function ($column) {
                            return "$column = ?";
                        },
                        $columns
                    )
                );

                adminQuery(
                    $pdo,
                    "UPDATE $table
                     SET $assignments
                     WHERE id = ?",
                    [...array_values($values), $id]
                );

            } else {

                $names = implode(', ', $columns);

                $slots = implode(
                    ', ',
                    array_fill(0, count($columns), '?')
                );

                adminQuery(
                    $pdo,
                    "INSERT INTO $table ($names)
                     VALUES ($slots)",
                    array_values($values)
                );
            }

            $savedId = $id ?: (int) $pdo->lastInsertId();

            $after = adminQuery(
                $pdo,
                "SELECT * FROM $table WHERE id = ?",
                [$savedId]
            )->fetch(PDO::FETCH_ASSOC);

            adminAudit(
                $pdo,
                $id ? 'update' : 'create',
                $table,
                $savedId,
                $before,
                $after
            );

            $successMessage = $singularTitles[$table]
                . ($id
                    ? ' updated successfully.'
                    : ' added successfully.');
        }

        $pdo->commit();

        $_SESSION['admin_notice'] = $successMessage;

        header('Location: ' . $url, true, 303);
        exit;

    } catch (DomainException $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $exception->getMessage();

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($exception->getMessage());

        if (
            $exception instanceof PDOException
            && $exception->getCode() === '23000'
        ) {

            $error = 'The record duplicates an existing entry or has linked records.';

        } else {

            $error = 'The change could not be saved.';
        }
    }
}

$search = trim(filter_input(INPUT_GET, 'q') ?? '');

$faculty = filter_input(
    INPUT_GET,
    'faculty',
    FILTER_VALIDATE_INT
) ?: 0;

$params = [];
$where = [];

$searchColumns = [
    'departments' => ['department_name'],
    'majors' => ['major_name'],
    'courses' => ['course_code', 'course_name'],
    'major_courses' => ['c.course_code', 'c.course_name']
][$table];

if ($search !== '') {

    $where[] = '(' . implode(
        ' OR ',
        array_map(
            static function ($column) {
                return "$column LIKE ?";
            },
            $searchColumns
        )
    ) . ')';

    $params = array_fill(
        0,
        count($searchColumns),
        '%' . $search . '%'
    );
}

if (
    $faculty
    && in_array($table, ['departments', 'majors'], true)
) {
    $where[] = 't.faculty_id = ?';
    $params[] = $faculty;
}

if ($major && $table === 'major_courses') {
    $where[] = 't.major_id = ?';
    $params[] = $major;
}

$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?: 0;
if ($year < 1 || $year > 7) { $year = 0; }
if ($table === 'courses' && ($faculty || $major || $year)) {
    $planConditions = ['mc.course_id = t.id'];
    if ($faculty) { $planConditions[] = 'm.faculty_id = ?'; $params[] = $faculty; }
    if ($major) { $planConditions[] = 'mc.major_id = ?'; $params[] = $major; }
    if ($year) { $planConditions[] = 'mc.study_year = ?'; $params[] = $year; }
    $where[] = 'EXISTS (SELECT 1 FROM major_courses mc JOIN majors m ON m.id = mc.major_id WHERE '
        . implode(' AND ', $planConditions) . ')';
}

$semester = filter_input(INPUT_GET, 'semester', FILTER_VALIDATE_INT) ?: 0;
if (!in_array($semester, [1, 2, 3], true)) { $semester = 0; }
if ($table === 'major_courses') {
    if ($faculty) { $where[] = 'm.faculty_id = ?'; $params[] = $faculty; }
    if ($year) { $where[] = 't.study_year = ?'; $params[] = $year; }
    if ($semester) { $where[] = 't.suggested_semester = ?'; $params[] = $semester; }
}
$query = "SELECT t.* FROM $table t";

if ($table === 'major_courses') {
    $query = 'SELECT t.*, c.credit_hours FROM major_courses t JOIN courses c ON c.id = t.course_id JOIN majors m ON m.id = t.major_id';
}

$rows = adminQuery(
    $pdo,
    $query
        . ($where
            ? ' WHERE ' . implode(' AND ', $where)
            : '')
        . ($table === 'major_courses' ? ' ORDER BY m.major_name, c.course_name ASC, c.course_code ASC, t.id' : ' ORDER BY t.id'),
    $params
)->fetchAll(PDO::FETCH_ASSOC);

$credits = $table === 'major_courses' && $major
    ? adminQuery(
        $pdo,
        'SELECT COALESCE(SUM(c.credit_hours), 0)
         FROM major_courses m
         JOIN courses c ON c.id = m.course_id
         WHERE m.major_id = ?',
        [$major]
    )->fetchColumn()
    : null;

$details = [];

if (
    $record
    && in_array($table, ['departments', 'majors'], true)
) {

    $column = $table === 'majors'
        ? 'major_id'
        : 'department_id';

    $details = adminQuery(
        $pdo,
        "SELECT full_name AS Name, email AS Email
         FROM users
         WHERE $column = ?
         AND role = ?
         ORDER BY full_name",
        [
            $id,
            $table === 'majors' ? 'student' : 'doctor'
        ]
    )->fetchAll(PDO::FETCH_ASSOC);

} elseif ($record && $table === 'courses') {

    $details = adminQuery(
        $pdo,
        'SELECT
            s.section_number AS Section,
            s.semester AS Semester,
            s.academic_year AS AcademicYear,
            u.full_name AS Instructor
         FROM course_sections s
         LEFT JOIN users u ON u.id = s.doctor_id
         WHERE s.course_id = ?
         ORDER BY
            s.academic_year DESC,
            s.semester,
            s.section_number',
        [$id]
    )->fetchAll(PDO::FETCH_ASSOC);
}

$notice = $_SESSION['admin_notice'] ?? '';

unset($_SESSION['admin_notice']);
?>

<!doctype html>
<html lang="en">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <title>
        <?= adminEscape($title) ?> - Smart University
    </title>

    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">

    <script src="js/admin.js" defer></script>

    <style>

        .academic-page-title {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .academic-page-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 65px;
            height: 65px;
            flex-shrink: 0;
            border-radius: 18px;
            background: rgba(255, 255, 255, 0.2);
            font-size: 34px;
        }

        .academic-page-title h1 {
            margin: 0;
        }

        .academic-page-label {
    display: block;
    color: #ffffff;
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 1.5px;
    margin-bottom: 6px;
}
        .admin-panel form.academic-record-form {
            display: flex;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 18px;
        }

        .admin-panel .academic-wide-field {
            flex: 1 1 340px;
            max-width: 500px;
            min-width: 0;
        }

        .academic-wide-field input {
            width: 100%;
            box-sizing: border-box;
        }

        .academic-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .admin-panel form.academic-delete-form {
            display: inline-flex;
            margin: 0;
            padding: 0;
        }

        .admin-portal .admin-panel button.academic-delete-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #dc2626 !important;
            color: white !important;
            border: none;
            border-radius: 8px;
            padding: 10px 16px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }

        .admin-portal .admin-panel button.academic-delete-button:hover {
            background: #b91c1c !important;
        }

        .academic-edit-link {
            color: #214c7b;
            font-weight: 600;
        }

        .academic-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 15px 20px;
            border-radius: 10px;
            margin: 18px 0;
        }

        .academic-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
            padding: 15px 20px;
            border-radius: 10px;
            margin: 18px 0;
        }

        @media (max-width: 600px) {

            .academic-page-icon {
                width: 48px;
                height: 48px;
                font-size: 26px;
            }

            .admin-panel .academic-wide-field {
                flex-basis: 100%;
                max-width: 100%;
            }
        }

    </style>

</head>

<body class="dashboard-page admin-portal">

<?php require __DIR__ . '/config/admin-navbar.php'; ?>

<main class="student-dashboard">

    <section class="student-welcome admin-page-heading">

        <div class="student-welcome-content">

            <div class="academic-page-title">

                <span class="academic-page-icon" aria-hidden="true">
                    <?= adminEscape($pageIcons[$table]) ?>
                </span>

                <div>

                    <span class="academic-page-label">
                        ADMIN PORTAL
                    </span>

                    <h1>
                        <?= adminEscape($title) ?>
                    </h1>

                </div>

            </div>

        </div>

    </section>

    <?php if ($error): ?>

        <p class="academic-error" role="alert">
            <?= adminEscape($error) ?>
        </p>

    <?php endif ?>

    <?php if ($notice): ?>

        <p class="academic-success" role="status">
            <?= adminEscape($notice) ?>
        </p>

    <?php endif ?>

    <section class="admin-panel">

        <h2>
            <?= $id ? 'Edit ' : 'Add ' ?>
            <?= adminEscape($singularTitles[$table]) ?>
        </h2>

        <form
            class="academic-record-form"
            method="post"
            action="<?= adminEscape(
                $url . ($id ? '&id=' . $id : '')
            ) ?>"
        >

            <input
                type="hidden"
                name="csrf"
                value="<?= adminEscape(portalToken()) ?>"
            >

            <?php foreach ($fields as $key => [$label, $options]): ?>

                <?php
                $value = $record[$key]
                    ?? ($key === 'major_id' ? $major : '');

                $wideField = in_array(
                    $key,
                    [
                        'department_name',
                        'major_name',
                        'course_name'
                    ],
                    true
                );
                ?>

                <label class="<?= $wideField
                    ? 'academic-wide-field'
                    : '' ?>">

                    <?= adminEscape($label) ?>

                    <?php if (is_array($options)): ?>

                        <select
                            name="<?= adminEscape($key) ?>"
                            required
                        >

                            <option value="">
                                Select
                            </option>

                            <?php foreach ($options as $optionId => $option): ?>

                                <?php
                                $optionValue = empty($fields[$key][2])
                                    ? $optionId
                                    : $option;
                                ?>

                                <option
                                    value="<?= adminEscape($optionValue) ?>"
                                    <?= (string) $value === (string) $optionValue
                                        ? 'selected'
                                        : '' ?>
                                >
                                    <?= adminEscape($option) ?>
                                </option>

                            <?php endforeach ?>

                        </select>

                    <?php else: ?>

                        <input
                            name="<?= adminEscape($key) ?>"
                            maxlength="<?= (int) $options ?>"
                            value="<?= adminEscape($value) ?>"
                            required
                        >

                    <?php endif ?>

                </label>

            <?php endforeach ?>

            <button
                class="admin-button"
                type="submit"
                name="action"
                value="save"
            >
                <?= $id ? 'Save Changes' : 'Save' ?>
            </button>

            <?php if ($id): ?>

                <a
                    class="academic-edit-link"
                    href="<?= adminEscape($url) ?>"
                >
                    Cancel
                </a>

            <?php endif ?>

            <?php if ($id && $table === 'major_courses'): ?>

                <button
                    type="submit"
                    name="action"
                    value="remove"
                    formnovalidate
                    data-confirm="Remove this course from the study plan?"
                >
                    Remove from plan
                </button>

            <?php endif ?>

        </form>

    </section>

    <?php if ($details): ?>

        <section class="admin-panel">

            <h2>
                <?= [
                    'departments' => 'Doctors',
                    'majors' => 'Students',
                    'courses' => 'Section offerings'
                ][$table] ?>
            </h2>

            <div class="admin-table">

                <table>

                    <thead>

                        <tr>

                            <?php foreach (array_keys($details[0]) as $key): ?>

                                <th scope="col">
                                    <?= adminEscape(
                                        $key === 'AcademicYear'
                                            ? 'Academic year'
                                            : $key
                                    ) ?>
                                </th>

                            <?php endforeach ?>

                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($details as $detail): ?>

                            <tr>

                                <?php foreach ($detail as $value): ?>

                                    <td>
                                        <?= adminEscape(
                                            $value ?? 'Unassigned'
                                        ) ?>
                                    </td>

                                <?php endforeach ?>

                            </tr>

                        <?php endforeach ?>

                    </tbody>

                </table>

            </div>

        </section>

    <?php endif ?>

    <section class="admin-panel">

        <h2>
            <?= adminEscape($title) ?> List
        </h2>

        <form method="get">

            <input
                type="hidden"
                name="view"
                value="<?= adminEscape($table) ?>"
            >

            <label>

                Search

                <input
                    name="q"
                    value="<?= adminEscape($search) ?>"
                    placeholder="Search..."
                >

            </label>

            <?php if (in_array($table, ['majors', 'departments', 'courses', 'major_courses'], true)): ?>

                <label>

                    Faculty

                    <select name="faculty">

                        <option value="">
                            All faculties
                        </option>

                        <?php foreach ($faculties as $key => $name): ?>

                            <option
                                value="<?= (int) $key ?>"
                                <?= $faculty === (int) $key
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= adminEscape($name) ?>
                            </option>

                        <?php endforeach ?>

                    </select>

                </label>

            <?php endif ?>

            <?php if (in_array($table, ['courses', 'major_courses'], true)): ?>
                <label>Major
                    <select name="major">
                        <option value="">All majors</option>
                        <?php foreach ($majors as $key => $name): ?>
                            <option value="<?= (int) $key ?>" <?= $major === (int) $key ? 'selected' : '' ?>><?= adminEscape($name) ?></option>
                        <?php endforeach ?>
                    </select>
                </label>
                <label>Study year
                    <select name="year">
                        <option value="">All years</option>
                        <?php for ($y = 1; $y <= 7; $y++): ?>
                            <option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor ?>
                    </select>
                </label>
                <?php if ($table === 'major_courses'): ?>
                    <label>Semester
                        <select name="semester">
                            <option value="">All semesters</option>
                            <?php foreach ([1 => 'First', 2 => 'Second', 3 => 'Summer'] as $number => $name): ?>
                                <option value="<?= $number ?>" <?= $semester === $number ? 'selected' : '' ?>><?= adminEscape($name) ?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                <?php endif ?>
                <a class="academic-edit-link" href="?view=<?= adminEscape($table) ?>">Clear filters</a>
            <?php endif ?>

            <button class="admin-button" type="submit">
                Filter
            </button>

        </form>

        <?php if ($table === 'major_courses'): ?>
            <p>Displayed study plan entries: <?= count($rows) ?></p>
            <p>Displayed credit hours: <?= (int) array_sum(array_column($rows, 'credit_hours')) ?></p>
        <?php endif ?>
        <?php if ($credits !== null): ?>

            <p>
                Total credit hours for the selected major (full plan):
                <?= (int) $credits ?>
            </p>

        <?php endif ?>

        <?php if (!$rows): ?>

            <p>No matching records.</p>

        <?php else: ?>

            <div class="admin-table">

                <table>

                    <thead>

                        <tr>

                            <?php foreach ($fields as [$label]): ?>

                                <th scope="col">
                                    <?= adminEscape($label) ?>
                                </th>

                            <?php endforeach ?>

                            <?php if ($table === 'majors'): ?>
                                <th scope="col">Faculty</th>
                            <?php endif ?>
                            <?php if ($table === 'major_courses'): ?><th scope="col">Credit hours</th><?php endif ?>
                            <th scope="col">
                                Actions
                            </th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($rows as $row): ?>

                            <tr>

                                <?php foreach ($fields as $key => [$label, $options]): ?>

                                    <?php
                                    $value = is_array($options)
                                        && empty($fields[$key][2])
                                            ? ($options[$row[$key]] ?? 'Unassigned')
                                            : $row[$key];
                                    ?>

                                    <td>
                                        <?= adminEscape($value) ?>
                                    </td>

                                <?php endforeach ?>

                                <?php if ($table === 'majors'): ?>
                                    <td><?= adminEscape($faculties[$row['faculty_id']] ?? 'Unassigned') ?></td>
                                <?php endif ?>
                                <?php if ($table === 'major_courses'): ?><td><?= (int) $row['credit_hours'] ?></td><?php endif ?>
                                <td>

                                    <div class="academic-actions">

                                        <a
                                            class="academic-edit-link"
                                            href="<?= adminEscape(
                                                $url . '&id=' . $row['id']
                                            ) ?>"
                                        >
                                            View or edit
                                        </a>

                                        <?php if (in_array($table, ['departments', 'majors', 'courses', 'major_courses'], true)): ?>

                                            <form
                                                class="academic-delete-form"
                                                method="post"
                                                action="<?= adminEscape(
                                                    $url . '&id=' . $row['id']
                                                ) ?>"
                                                onsubmit="return confirm('<?= $table === 'major_courses' ? 'Remove this course from this study plan only?' : 'Are you sure you want to delete this record? This action cannot be undone.' ?>');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf"
                                                    value="<?= adminEscape(portalToken()) ?>"
                                                >

                                                <button
                                                    class="academic-delete-button"
                                                    type="submit"
                                                    name="action"
                                                    value="<?= $table === 'major_courses' ? 'remove' : 'delete' ?>"
                                                >
                                                    <?= $table === 'major_courses' ? 'Remove' : 'Delete' ?>
                                                </button>

                                            </form>

                                        <?php endif ?>

                                    </div>

                                </td>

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
