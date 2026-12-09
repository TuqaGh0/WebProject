<?php
require_once __DIR__ . '/config/admin-auth.php';
require_once __DIR__ . '/config/db.php';

require_once __DIR__ . '/config/academic-semester.php';
$activeTerm = activeAcademicSemester($pdo);

$counts = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM users WHERE role = 'student') AS Students,
        (SELECT COUNT(*) FROM users WHERE role = 'doctor') AS Instructors,
        (SELECT COUNT(*) FROM courses) AS Courses,
        (SELECT COUNT(*) FROM departments) AS Departments,
        (SELECT COUNT(*) FROM majors) AS Majors
")->fetch(PDO::FETCH_ASSOC);

if ($activeTerm) {
    $termCounts = $pdo->prepare('SELECT COUNT(DISTINCT s.id), COUNT(e.id)
        FROM course_sections s LEFT JOIN enrollments e ON e.section_id = s.id
        WHERE s.semester = ? AND s.academic_year = ?');
    $termCounts->execute([$activeTerm['semester'], $activeTerm['academic_year']]);
    [$counts['Active sections'], $counts['Semester enrollments']] = $termCounts->fetch(PDO::FETCH_NUM);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Portal - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
</head>
<body class="dashboard-page admin-portal admin-dashboard">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard">
    <section class="student-welcome" aria-labelledby="admin-welcome">
        <div class="student-welcome-content">
            <span class="student-welcome-label">ADMIN PORTAL</span>
            <h1 id="admin-welcome">Welcome, <?= htmlspecialchars($_SESSION['full_name'], ENT_QUOTES, 'UTF-8') ?></h1>
        </div>
        <div class="student-welcome-decoration" aria-hidden="true">&#127963;</div>
    </section>
    <section class="student-dashboard-services" aria-labelledby="academic-overview">
        <div class="student-dashboard-heading"><h2 id="academic-overview">Academic Overview</h2></div>
        <dl class="admin-dashboard-term">
            <div>
                <dt>Active semester</dt>
                <dd><?= $activeTerm ? htmlspecialchars($activeTerm['semester'] . ' Semester, ' . $activeTerm['academic_year'], ENT_QUOTES, 'UTF-8') : 'No active semester' ?></dd>
            </div>
            <div>
                <dt>Course registration</dt>
                <dd class="<?= !empty($activeTerm['can_register']) ? 'admin-registration-open' : '' ?>">
                    <?= !empty($activeTerm['can_register']) ? 'Open' : 'Closed' ?>
                </dd>
            </div>
        </dl>
        <dl class="admin-dashboard-stats">
            <?php foreach ($counts as $label => $count): ?>
                <div>
                    <dt><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></dt>
                    <dd><?= number_format((int) $count) ?></dd>
                </div>
            <?php endforeach ?>
        </dl>
    </section>

    <nav class="student-dashboard-services" aria-labelledby="management-tools">
        <div class="student-dashboard-heading"><h2 id="management-tools">Management Tools</h2></div>
        <div class="student-dashboard-grid">
            <?php foreach ([
                ['admin-users.php?role=student', 'Students', '&#127891;', 'blue'],
                ['admin-users.php?role=doctor', 'Instructors', '&#128100;', 'purple'],
                ['admin-academics.php?view=departments', 'Departments', '&#127963;', 'teal'],
                ['admin-academics.php?view=majors', 'Majors', '&#128214;', 'green'],
                ['admin-academics.php?view=courses', 'Courses', '&#128218;', 'orange'],
                ['admin-academics.php?view=major_courses', 'Study Plans', '&#128203;', 'pink'],
                ['admin-semesters.php', 'Academic Semesters', '&#128197;', 'blue'],
                ['admin-registration.php', 'Registration Management', '&#128467;', 'teal'],
                ['admin-audit-log.php', 'Audit Log', '&#128196;', 'purple'],
            ] as [$url, $label, $icon, $color]): ?>
                <?php $action = $label === 'Audit Log' ? 'View Audit Log' : 'Manage ' . $label; ?>
                <a class="student-dashboard-card admin-management-card" href="<?= $url ?>" aria-label="<?= $action ?>">
                    <span class="student-card-icon student-icon-<?= $color ?>" aria-hidden="true"><?= $icon ?></span>
                    <h3><?= $label ?></h3>
                    <?php if ($label === 'Registration Management'): ?><p>Manage course offerings, sections, schedules, and student registrations.</p><?php endif ?>
                    <span class="admin-button" aria-hidden="true"><?= $action ?> &rarr;</span>
                </a>
            <?php endforeach ?>
        </div>
    </nav>
</main>
</body>
</html>
