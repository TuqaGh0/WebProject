# Registration Management

Registration Management is available from the Admin Dashboard and the shared Admin navigation. The module includes semester statistics, individual and bulk offerings, section and meeting management, rosters, a weekly master schedule, classroom availability, administrative enrollment and transfers, workload, analytics, recommendations, nine reports, and semester copying. Students register through their existing registration page. Doctors use Assigned Sections and their existing teaching tools.

## Install in XAMPP

1. Export the existing database from phpMyAdmin, including data and table definitions. Keep the backup outside the web root. Restore it into a disposable database to verify the migration before using your working database.
2. Use PHP 8.1 or newer with PDO MySQL and MySQL or MariaDB. Confirm the existing foundation, academics, and semesters migrations are in place. Those migrations are described in [README.md](README.md) and [database/admin-semesters.sql](database/admin-semesters.sql).
3. Before applying the migration, check that every historical section has a corresponding semester. If the following query returns rows, create the missing semester records in Academic Semesters with the institution’s correct dates, then rerun the check:

   ```sql
   SELECT DISTINCT s.academic_year, s.semester
   FROM course_sections s
   LEFT JOIN academic_semesters a
       ON a.academic_year = s.academic_year AND a.semester = s.semester
   WHERE a.id IS NULL;
   ```

4. Pause portal writes while importing [database/admin-registration.sql](database/admin-registration.sql). Import it into the same database configured in `config/db.php`. Check that course offerings are present before opening the updated portal. Importing again backfills any qualifying missing offerings without duplicating existing rows.
5. Deploy the PHP, CSS, and JavaScript files together. Start Apache and MariaDB in XAMPP. Sign in with an administrator account, or provision one using `scripts/create-admin.php` following the existing Admin foundation instructions.
6. Set registration dates and enable registration through Academic Semesters. Instructor eligibility uses active Doctor accounts, rows in `doctor_course_permissions`, and the departments of the majors that list the course. Where the catalog has no department mapping for a course, explicit permission is sufficient.

### Optional configuration

| Server environment variable | Purpose |
| --- | --- |
| `PORTAL_REGISTRATION_CREDIT_LIMIT` | Positive maximum credit hours per student and semester. Applies equally to Student and Admin enrollment. |
| `PORTAL_WEEKLY_TEACHING_HOURS` | Positive numeric weekly teaching limit in whole hours. Produces workload warnings. |
| `PORTAL_ADMIN_REGISTRATION_CODE` | Existing public admin signup can be enabled with a server-managed secret. By default, admin accounts are provisioned through the CLI. |

Set these in your server environment and restart Apache if applicable. Credit and workload limits remain unset until configured. Blank registration boundary dates retain the existing Academic Semesters behavior. Registration still requires the active, enabled semester and observes every configured boundary.

### Database changes

The migration reuses `course_offerings` when present and creates it for older installations. It backfills distinct semester and course pairs using the existing sections. It adds an index on section academic year, semester, and instructor. The existing unique constraints cover a course offering’s semester identity, a section number’s identity within a course and term, and the student and section enrollment pair. Section numbers are positive integers, matching the installed schema.

Course sections, weekly meetings, the catalog, student registrations, grades, attendance, submissions, and audit records keep their existing tables. A semester row lock coordinates section changes and enrollments. Student and administrative registration both recheck eligibility, schedule, and capacity within the transaction. A transfer updates the original enrollment only after checking the destination. The semester copy preview runs the same validations and rolls back the trial. Confirming revalidates the selected items and commits the copy and its audit entries together.

## Verify on a restored database

1. In the Admin portal, select a semester, offer several catalog courses, and add a section with meetings in different rooms and at different times. Compare the Overview and roster counts with the database. Repeat with an upcoming and an ended semester. Verify the ended term remains readable.
2. Try duplicate section numbers, same-room and same-instructor overlaps, invalid meeting times, and a capacity below enrollment. Try a meeting that starts when another ends. After registering a student, try editing the section into their other class time.
3. In the Student portal, test add and drop, then inspect My Courses and Schedule. Check the linked Assignment, Attendance, Grades, and Transcript pages. Try registering when the period is closed, out of plan, in an already passed course, and in a full section. Use separate sessions for two students competing for a single seat.
4. In Admin Student Registrations, register a student, drop a registration, and transfer between two sections. Try a full transfer destination and confirm the original enrollment survives. Try dropping a registration with grades, attendance, or a submission. Check the Admin Audit Log for the administrator, reason, and record changes.
5. Sign in as a Doctor and check Assigned Sections, Teaching Courses, attendance, assignments, and grades. Open another instructor’s roster ID and confirm it reveals no student data. Try opening the Admin module as both a Student and a Doctor.
6. Filter the Master Schedule by room and instructor. Check classroom availability for an occupied and an adjacent slot. Compare Instructor Workload to the duration of actual meetings. Check Analytics for course registration totals and distinct student counts.
7. In Copy Previous Semester, select offerings and sections, edit the draft, validate, then confirm. Test an intentionally conflicting draft. Verify the destination has no copied enrollments, grades, or attendance.
8. Open Reports, apply filters, and check CSV and browser printing. Choose Save as PDF in the browser print dialog. Check that the roster CSV matches the selected section and filters.

## Actual verification

Verified on **December 9, 2026** using PHP 8.3.20, MariaDB 10.11.11, and headless Chrome. Database mutations and screenshots used disposable copies of the local test database. The existing database was left untouched.

| Area | Result |
| --- | --- |
| Syntax | All 48 PHP files passed lint. The registration JavaScript passed Node syntax checking. |
| Migration | With an existing offerings table, existing rows survived. With the table absent, migration recreated and backfilled three offerings. Reapplying it retained three distinct offerings. Added index verified. |
| Portal entry points | Rendered all ten registration tabs, section details, edit, and student details. Checked five Admin, nine Student, and seven Doctor routes. Student and Doctor sessions were redirected from the Admin module. |
| Offerings and sections | Verified bulk offer, duplicate rejection, removal, protected offering rejection, multiple meetings, deletion of an unused section, duplicate section rejection, invalid capacity and times, ineligible instructor rejection, instructor and room overlap rejection, and adjacent times. |
| Semester and copy | Verified upcoming-term preparation, ended-term edit rejection, copy dry-run rollback, confirmed copy, duplicate copy conflict, equivalent times in different semesters, and zero copied enrollments. |
| Student registrations | Verified Student add and drop, Admin add and drop, duplicate course rejection, inactive student rejection, study-plan rejection, passed-course rejection, failed-course repeat, protected-grade rejection, and closed-period rejection. |
| Transfer and capacity | Verified a successful transfer, persistence of the original enrollment after a full-destination failure, capacity reduction rejection, and rejection of a schedule change that would conflict for an enrolled student. |
| Concurrent enrollment | Two simultaneous Student requests sent to separate PHP server processes competed for one seat. One succeeded, one received a full-section response, and MariaDB stored one enrollment. |
| Configured limits and room checks | Verified the configured credit limit in both portals, a configurable workload warning, and an occupied classroom slot followed by an available adjacent slot. |
| Authorization and audit | Verified missing-CSRF rejection, Doctor section writes rejected, assigned course and roster visibility, another Doctor’s roster denied, public Admin signup disabled without its server setting, and nine administrative enrollment audit records with reasons. |
| Reporting and UI | Downloaded every CSV report type and verified formula-prefix neutralization. Generated a PDF through Chrome printing. Chrome exercised the meeting editor and preview and checked the mobile overview for horizontal overflow. |

### Verification scope and limits

- The installed schema has no catalog prerequisites, room inventory, or waiting list. Classroom availability lists rooms observed in the selected semester, excludes legacy blank or punctuation-only room labels, and compares rooms by their recorded names after trimming and case folding. Recommendations use occupancy and recorded schedules.
- Nearly full means at least 90% occupied with seats remaining. Low enrollment recommendations use 15% occupancy or less. Archived and ended semester records are available for viewing. The portal does not introduce a section cancellation status.
- Workload and credit limits are optional server settings. Instructor permissions are maintained in the existing permission table.
- Portal route checks covered rendering. Full regression tests across unrelated edits, uploads, grading, attendance, and advisor workflows remain outside the verification performed. Tests covered protected grade records. The attendance and submission protection branches still need separate verification.
- Deployment to the working XAMPP database remains a setup step.

## Screenshots

- Admin [Dashboard](screenshots/admin-dashboard.png), [Overview](screenshots/overview.png), and [Mobile overview](screenshots/mobile-overview.png)
- [Course offerings](screenshots/course-offerings.png), [Sections](screenshots/sections.png), [Section preview](screenshots/section-preview.png), and [Section details](screenshots/section-details.png)
- [Master schedule](screenshots/master-schedule.png), [Student registrations](screenshots/student-registrations.png), and [Instructor workload](screenshots/instructor-workload.png)
- [Analytics](screenshots/registration-analytics.png), [Recommendations](screenshots/recommendations.png), [Reports](screenshots/reports.png), and [Copy previous semester](screenshots/copy-semester.png)
- [Student registration](screenshots/student-registration.png) and [Doctor assigned sections](screenshots/doctor-assigned-sections.png)

## File inventory

| Change | Files |
| --- | --- |
| New entry point and registration services | `admin-registration.php`, `config/registration-admin.php`, `config/registration-service.php` |
| New queries and presentation | `config/registration-data.php`, `config/registration-view.php`, `config/registration-panels.php`, `config/registration-recommendations.php`, `css/registration-admin.css`, `js/registration-admin.js` |
| New migration and delivery documentation | `database/admin-registration.sql`, `REGISTRATION-MANAGEMENT.md`, `screenshots/*.png` |
| Updated Admin and semester integration | `admin-dashboard.php`, `config/admin-navbar.php`, `config/academic-semester.php`, `README.md` |
| Updated Student registration | `registration.php` |
| Updated Doctor assignment and ownership | `manage-course-offerings.php`, `doctor-dashboard.php`, `doctor-courses.php`, `doctor-students.php`, `manage-assignments.php`, `download-assignment-file.php`, `download-student-submission.php` |
| Updated authentication and session headers | `config/db.php`, `api/login.php`, `api/logout.php`, `api/register.php`, `assignment-submissions.php`, `attendance.php`, `courses.php`, `gpa.php`, `manage-grades.php`, `my-attendance.php`, `my-grades.php`, `schedule.php`, `transcript.php` |
