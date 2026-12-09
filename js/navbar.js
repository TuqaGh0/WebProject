
document.addEventListener("DOMContentLoaded", function () {

    const navbar = document.getElementById("main-navbar");

    if (!navbar) {
        return;
    }

    const currentPage =
        window.location.pathname.split("/").pop() || "dashboard.php";

    const pages = [
        { name: "Dashboard", link: "dashboard.php" },
        { name: "My Courses", link: "courses.php" },
        { name: "Schedule", link: "schedule.php" },
        { name: "Assignments", link: "assignments.php" },
        { name: "My Grades", link: "my-grades.php" },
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

    function adjustNavbar() {

        const desktop = window.innerWidth >= 1100;
        const nav = navbar.querySelector(".nav-links");
        const logo = navbar.querySelector(".logo");

        navbar.style.setProperty("display", "flex", "important");
        navbar.style.setProperty("flex-direction",
            desktop ? "row" : "column", "important");
        navbar.style.setProperty("align-items", "center", "important");
        navbar.style.setProperty("padding", "18px 2%", "important");
        navbar.style.setProperty("gap", "18px", "important");

        logo.style.setProperty("font-size", "22px", "important");
        logo.style.setProperty("white-space", "nowrap", "important");
        logo.style.setProperty("flex-shrink", "0", "important");

        nav.style.setProperty("display", "flex", "important");
        nav.style.setProperty("flex-wrap",
            desktop ? "nowrap" : "wrap", "important");
        nav.style.setProperty("gap", "12px", "important");
        nav.style.setProperty("align-items", "center", "important");
        nav.style.setProperty("justify-content",
            desktop ? "flex-end" : "center", "important");
        nav.style.setProperty("min-width", "0", "important");
        nav.style.setProperty("max-width", "100%", "important");
        nav.style.setProperty("overflow-x",
            desktop ? "auto" : "visible", "important");

        nav.querySelectorAll("a").forEach(function (link) {
            link.style.setProperty("margin", "0", "important");
            link.style.setProperty("padding", "0", "important");
            link.style.setProperty("font-size", "13px", "important");
            link.style.setProperty("white-space", "nowrap", "important");
            link.style.setProperty("flex-shrink", "0", "important");
        });
    }

    adjustNavbar();

    window.addEventListener("resize", adjustNavbar);

});