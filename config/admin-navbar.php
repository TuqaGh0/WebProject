<?php
$adminCurrentPage = basename($_SERVER['SCRIPT_NAME']);
$adminCurrentView = '';
if ($adminCurrentPage === 'admin-academics.php') {
    $adminCurrentView = $_GET['view'] ?? 'departments';
} elseif ($adminCurrentPage === 'admin-users.php') {
    $adminCurrentView = $_GET['role'] ?? 'student';
}
$adminNavigation = [
    ['Dashboard', 'admin-dashboard.php', ''],
    ['Students', 'admin-users.php', 'student'],
    ['Instructors', 'admin-users.php', 'doctor'],
    ['Departments', 'admin-academics.php', 'departments'],
    ['Majors', 'admin-academics.php', 'majors'],
    ['Courses', 'admin-academics.php', 'courses'],
    ['Study Plans', 'admin-academics.php', 'major_courses'],
    ['Academic Semesters', 'admin-semesters.php', ''],
    ['Registration Management', 'admin-registration.php', ''],
    ['Audit Log', 'admin-audit-log.php', '']
];
?>
<header class="navbar admin-navbar">
    <div class="logo">&#127891; Smart University</div>
    <nav class="nav-links" aria-label="Admin navigation">
        <?php foreach ($adminNavigation as [$navLabel, $navPage, $navView]): ?>
            <?php
            if ($adminCurrentPage === $navPage && $adminCurrentView === $navView) {
                continue;
            }
            $navParameter = $navPage === 'admin-users.php' ? 'role' : 'view';
            $navHref = $navPage . ($navView !== '' ? '?' . $navParameter . '=' . $navView : '');
            ?>
            <a href="<?= htmlspecialchars($navHref, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($navLabel, ENT_QUOTES, 'UTF-8') ?></a>
        <?php endforeach; ?>
        <a href="index.html">Home</a>
        <form method="post" action="api/logout.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(portalToken(), ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="admin-sign-out">Sign out</button>
        </form>
    </nav>
</header>
