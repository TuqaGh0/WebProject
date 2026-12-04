
document.addEventListener("DOMContentLoaded", function () {

    const navbar = document.getElementById("main-navbar");

    if (!navbar) {
        return;
    }

    const currentPage =
        window.location.pathname.split("/").pop() || "dashboard.php";

    const pages = [
        { name: "Dashboard", link: "dashboard.php" },
{ name: "My Courses", link: "courses.php" },        { name: "Schedule", link: "schedule.php" },
        { name: "Assignments", link: "assignments.php" },
        { name: "GPA Calculator", link: "gpa.php" },
      { name: "Transcript", link: "transcript.php" },
      { name: "Attendance", link: "my-attendance.php" },
        { name: "Registration", link: "registration.php" },
        { name: "Academic Advisor", link: "academic-advisor.php" },
        { name: "Home", link: "index.html" },
        { name: "Logout", link: "api/logout.php" }
    ];

    let links = "";

    pages.forEach(function (page) {

        if (page.link !== currentPage) {
            links += `<a href="${page.link}">${page.name}</a>`;
        }

    });

    navbar.innerHTML = `
        <div class="logo">🎓 Smart University</div>

        <nav class="nav-links">
            ${links}
        </nav>
    `;

});
