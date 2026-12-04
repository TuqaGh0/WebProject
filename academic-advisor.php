<?php
require_once __DIR__ . '/config/student-auth.php';
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Academic Advisor - Smart University</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/advisor.css">
    <script src="js/navbar.js" defer></script>
    <script src="js/advisor.js" defer></script>
</head>
<body class="dashboard-page">
<header class="navbar" id="main-navbar"></header>
<main class="student-dashboard advisor-page">
    <h1>Academic Advisor</h1>
    <p>Ask Daleel what to take next, which courses you have passed, or how many credits remain in your study plan. You can also ask about An-Najah academic policies.</p>
    <section class="advisor-panel" aria-label="Chat with Daleel">
        <div id="advisor-messages" class="advisor-messages" role="log" aria-label="Conversation"></div>
        <p id="advisor-status" role="status"></p>
        <form id="advisor-form" method="post" action="api/advisor-chat.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(portalToken(), ENT_QUOTES, 'UTF-8') ?>">
            <label for="advisor-language">Answer language</label>
            <select id="advisor-language" name="language">
                <option value="en">English</option>
                <option value="ar">Arabic</option>
                <option value="levantine">Palestinian Arabic</option>
            </select>
            <label for="advisor-question">Your question</label>
            <textarea id="advisor-question" name="question" rows="3" maxlength="2000" required dir="auto"></textarea>
            <button type="submit">Send question</button>
            <button type="button" id="advisor-reset">New conversation</button>
        </form>
    </section>
</main>
</body>
</html>
