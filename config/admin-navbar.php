<header class="navbar admin-navbar">
    <div class="logo">&#127891; Smart University</div>
    <nav class="nav-links" aria-label="Admin navigation">
        <a href="admin-dashboard.php"<?= basename($_SERVER['SCRIPT_NAME']) === 'admin-dashboard.php' ? ' aria-current="page"' : '' ?>>Dashboard</a>
        <a href="index.html">Home</a>
        <form method="post" action="api/logout.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(portalToken(), ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="admin-sign-out">Sign out</button>
        </form>
    </nav>
</header>
