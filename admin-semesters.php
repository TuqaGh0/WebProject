<?php
require_once __DIR__ . '/config/admin-tools.php';
require_once __DIR__ . '/config/academic-semester.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$error = '';
$today = $pdo->query('SELECT CURRENT_DATE()')->fetchColumn();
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
        if ($before && $action === 'delete') {
            if ($before['is_active']) { throw new DomainException('An active semester cannot be deleted.'); }
            $refs = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'academic_semesters' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($refs as $ref) {
                $table = '`' . str_replace('`', '``', $ref['TABLE_NAME']) . '`';
                $column = '`' . str_replace('`', '``', $ref['COLUMN_NAME']) . '`';
                if (adminQuery($pdo, "SELECT 1 FROM $table WHERE $column = ? LIMIT 1 FOR UPDATE", [$id])->fetchColumn()) {
                    throw new DomainException('This semester has linked records and cannot be deleted.');
                }
            }
            if (adminQuery($pdo, 'SELECT 1 FROM course_sections WHERE semester = ? AND academic_year = ? LIMIT 1 FOR UPDATE', [$before['semester'], $before['academic_year']])->fetchColumn()) {
                throw new DomainException('This semester has assigned sections and cannot be deleted.');
            }
            adminQuery($pdo, 'DELETE FROM academic_semesters WHERE id = ?', [$id]);
            adminAudit($pdo, 'delete', 'academic_semesters', $id, $before, null);
            $pdo->commit();
            $_SESSION['admin_notice'] = 'Semester deleted.';
            header('Location: admin-semesters.php', true, 303);
            exit;
        } elseif ($before && $action === 'activate') {
            if ($before['end_date'] && $before['end_date'] < $today) {
                throw new DomainException('An ended semester cannot be activated.');
            }
            if ($previousActive && (int) $previousActive['id'] !== $id) {
                $oldId = (int) $previousActive['id'];
                $oldRow = adminQuery($pdo, "SELECT $columns FROM academic_semesters WHERE id = ?", [$oldId])->fetch(PDO::FETCH_ASSOC);
                adminQuery($pdo, 'UPDATE academic_semesters SET is_active = 0, registration_open = 0 WHERE id = ?', [$oldId]);
                adminAudit($pdo, 'deactivate', 'academic_semesters', $oldId, $oldRow, array_replace($oldRow, ['is_active' => 0, 'registration_open' => 0]));
            }
            adminQuery($pdo, 'UPDATE academic_semesters SET is_active = 1 WHERE id = ?', [$id]);
        } elseif ($before && $action === 'archive') {
            if (!$before['end_date'] || $before['end_date'] >= $pdo->query('SELECT CURRENT_DATE()')->fetchColumn()) {
                throw new DomainException('Only completed semesters can be archived.');
            }
            adminQuery($pdo, 'UPDATE academic_semesters SET archived_at = CURRENT_TIMESTAMP, registration_open = 0, is_active = 0 WHERE id = ?', [$id]);
        } elseif ($action === 'save') {
            $semester = $before['semester'] ?? filter_input(INPUT_POST, 'semester');
            $year = $before['academic_year'] ?? trim(filter_input(INPUT_POST, 'academic_year') ?? '');
            if (!in_array($semester, ['First', 'Second', 'Summer'], true) || !preg_match('~^(\d{4})/(\d{4})$~', $year, $parts)
                || (int) $parts[2] !== (int) $parts[1] + 1) {
                throw new DomainException('Select a semester and enter consecutive years such as 2026/2027.');
            }
            if (!$before && adminQuery($pdo, 'SELECT id FROM academic_semesters WHERE semester = ? AND academic_year = ? FOR UPDATE', [$semester, $year])->fetchColumn()) {
                throw new DomainException('This semester and academic year already exist.');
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
            if (($dates['registration_start'] === null) !== ($dates['registration_end'] === null)) {
                throw new DomainException('Enter both registration dates or leave both empty.');
            }
            if (isset($_POST['registration_open']) && (!$dates['registration_start'] || !$dates['registration_end'])) {
                throw new DomainException('Set both registration dates before allowing registration.');
            }
            if ($dates['end_date'] && $dates['registration_end'] && $dates['registration_end'] > $dates['end_date']) {
                throw new DomainException('Registration cannot end after the semester ends.');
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
$years = array_values(array_unique(array_column($terms, 'academic_year')));
function termStatus(array $term, string $today): string {
    if ($term['archived_at']) return 'Archived';
    if ($term['end_date'] && $term['end_date'] < $today) return 'Ended';
    if ($term['start_date'] > $today) return 'Upcoming';
    return $term['is_active'] ? 'Active' : 'Inactive';
}
function termRegistration(array $term, string $today): string {
    if ($term['archived_at'] || ($term['end_date'] && $term['end_date'] < $today) || !$term['registration_open']) return 'Closed';
    if (!$term['registration_start'] || !$term['registration_end']) return $term['is_active'] ? 'Open' : 'Scheduled';
    if ($term['registration_end'] < $today) return 'Closed';
    if (!$term['is_active'] || $term['registration_start'] > $today) return 'Scheduled';
    return 'Open';
}
$filters = [];
foreach (['year','semester','status','registration'] as $key) $filters[$key] = filter_input(INPUT_GET, $key) ?? '';
$terms = array_values(array_filter($terms, static function ($term) use ($filters, $today) {
    $values = ['year'=>$term['academic_year'], 'semester'=>$term['semester'], 'status'=>termStatus($term,$today), 'registration'=>termRegistration($term,$today)];
    foreach ($filters as $key=>$value) if ($value !== '' && $values[$key] !== $value) return false;
    return true;
}));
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
<style>
.sem-heading,.sem-title,.sem-actions {display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.sem-heading {justify-content:space-between;width:100%}.sem-title h1{margin:0}.sem-icon{display:grid;place-items:center;width:65px;height:65px;border-radius:18px;background:#ffffff33;font-size:34px}.sem-label{display:block;color:white!important;font-size:12px;letter-spacing:1.5px;margin-bottom:6px}.sem-back{color:white!important;border:1px solid #ffffff99;padding:10px 16px;border-radius:8px;text-decoration:none}.sem-actions{flex-wrap:nowrap;white-space:nowrap}.admin-panel form.sem-delete-form{display:inline;margin:0;padding:0}.admin-portal .admin-panel button.sem-delete{background:#dc2626;color:white;border-color:#dc2626;padding:7px 12px;border-radius:6px}.sem-good{color:#15803d;font-weight:700}.sem-bad{color:#b91c1c;font-weight:700}.sem-neutral{color:#64748b;font-weight:700}.admin-panel label.sem-check{display:flex;align-items:center;gap:8px}.admin-panel label.sem-check input{min-height:0;width:auto}
</style></head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome admin-page-heading">
        <div class="student-welcome-content sem-heading"><div class="sem-title"><span class="sem-icon" aria-hidden="true">📅</span><div><span class="sem-label">ADMIN PORTAL</span><h1>Academic Semesters</h1></div></div><?php if ($record): ?><a class="sem-back" href="admin-semesters.php">&#8592; Back to Semesters</a><?php endif ?></div>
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
                <label class="sem-check"><input type="checkbox" name="registration_open" <?= !empty($record['registration_open']) ? 'checked' : '' ?>> Allow registration</label>
                <button class="admin-button" type="submit">Save</button>
                <?php if ($record && !$record['is_active'] && termStatus($record,$today)!=='Ended'): ?>
                    <button type="submit" name="action" value="activate" formnovalidate data-confirm="Set this as the active semester?">Set active</button>
                <?php endif ?>
                <?php if ($record && termStatus($record,$today)==='Ended'): ?>
                    <button type="submit" name="action" value="archive" formnovalidate data-confirm="Archive this semester?">Archive</button>
                <?php endif ?>
            </form>
        </section>
    <?php endif ?>
    <?php if ($record && $record['archived_at']): ?>
    <section class="admin-panel"><h2>Archived semester</h2><p><?= adminEscape($record['semester'].' '.$record['academic_year']) ?></p><?php foreach ($fields as $field=>$label): ?><p><?= adminEscape($label) ?>: <?= adminEscape($record[$field] ?? 'Not set') ?></p><?php endforeach ?></section>
    <?php endif ?>
    <?php if (!$record): ?>
    <section class="admin-panel">
        <h2>Semester records</h2>
        <form method="get">
        <?php foreach (['year'=>['Academic year',$years],'semester'=>['Semester',['First','Second','Summer']],'status'=>['Status',['Active','Inactive','Upcoming','Ended','Archived']],'registration'=>['Registration',['Open','Closed','Scheduled','Not scheduled']]] as $key=>[$label,$options]): ?>
        <label><?= adminEscape($label) ?><select name="<?= adminEscape($key) ?>"><option value="">All</option><?php foreach ($options as $option): ?><option value="<?= adminEscape($option) ?>" <?= $filters[$key]===$option?'selected':'' ?>><?= adminEscape($option) ?></option><?php endforeach ?></select></label>
        <?php endforeach ?><button class="admin-button" type="submit">Filter</button><a href="admin-semesters.php">Clear filters</a></form>
        <p>Displayed semesters: <?= count($terms) ?></p>
        <div class="admin-table"><table>
            <thead><tr><th>Semester</th><th>Academic year</th><th>Start date</th><th>End date</th><th>Status</th><th>Registration opens</th><th>Registration closes</th><th>Registration</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($terms as $term): ?><tr>
                    <td><a href="?id=<?= (int) $term['id'] ?>"><?= adminEscape($term['semester']) ?></a></td>
                    <td><?= adminEscape($term['academic_year']) ?></td>
                    <td><?= adminEscape($term['start_date']) ?></td>
                    <td><?= adminEscape($term['end_date']) ?></td>
                    <td class="<?= termStatus($term,$today)==='Active'?'sem-good':(termStatus($term,$today)==='Ended'?'sem-bad':'sem-neutral') ?>"><?= adminEscape(termStatus($term,$today)) ?></td>
                    <td><?= adminEscape($term['registration_start'] ?? 'Not set') ?></td><td><?= adminEscape($term['registration_end'] ?? 'Not set') ?></td>
                    <td class="<?= termRegistration($term,$today)==='Open'?'sem-good':(termRegistration($term,$today)==='Closed'?'sem-bad':'sem-neutral') ?>"><?= adminEscape(termRegistration($term,$today)) ?></td>
                    <td><div class="sem-actions"><a href="?id=<?= (int)$term['id'] ?>"><?= $term['archived_at']?'View':'View or edit' ?></a><?php if (!$term['is_active'] && !$term['archived_at']): ?><form class="sem-delete-form" method="post" action="?id=<?= (int)$term['id'] ?>"><input type="hidden" name="csrf" value="<?= adminEscape(portalToken()) ?>"><button class="sem-delete" name="action" value="delete" data-confirm="Permanently delete this semester?" type="submit">Delete</button></form><?php endif ?></div></td>
                </tr><?php endforeach ?>
            </tbody>
        </table></div>
    </section>
<?php endif ?>
</main>
</body>
</html>
