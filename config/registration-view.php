<?php
function regFormToken(): void
{
    echo '<input type="hidden" name="csrf" value="', adminEscape(portalToken()), '">';
}

function regPaginator(int $total, int $page): void
{
    $pages = max(1, (int) ceil($total / 30));
    if ($pages < 2) {
        return;
    }
    echo '<nav class="reg-actions no-print" aria-label="Pagination">';
    if ($page > 1) {
        echo '<a href="', adminEscape(regUrl(['page' => max(1, min($pages, $page - 1))])), '">Previous</a>';
    }
    echo '<span>Page ', $page, ' of ', $pages, '</span>';
    if ($page < $pages) {
        echo '<a href="', adminEscape(regUrl(['page' => $page + 1])), '">Next</a>';
    }
    echo '</nav>';
}

function regMeter(array $section): void
{
    echo '<span class="reg-status" data-status="', adminEscape($section['status']), '">', adminEscape($section['status']), '</span> ',
        number_format($section['percent'], 1), '% <progress max="100" value="', min(100, $section['percent']), '">',
        number_format($section['percent'], 1), '%</progress>';
}

function regMeetingEditor(string $prefix, array $meetings): void
{
    echo '<div class="reg-meetings" data-meetings><h4>Weekly meetings</h4><div data-meeting-list>';
    foreach (($meetings ?: [[]]) as $index => $meeting) {
        regMeetingRow($prefix . '[' . $index . ']', $meeting);
    }
    echo '</div><template>';
    regMeetingRow($prefix . '[INDEX]', []);
    echo '</template><button class="admin-button" data-add-meeting type="button">Add Meeting</button></div>';
}

function regMeetingRow(string $name, array $meeting): void
{
    echo '<div class="reg-fields reg-meeting" data-meeting>';
    regSelect($name . '[day_of_week]', 'Day', array_combine(REGISTRATION_DAYS, REGISTRATION_DAYS), $meeting['day_of_week'] ?? '', true);
    foreach (['start_time' => 'Start time', 'end_time' => 'End time', 'room' => 'Room'] as $field => $label) {
        $value = $meeting[$field] ?? '';
        echo '<label>', $label, '<input required type="', $field === 'room' ? 'text" maxlength="50' : 'time',
            '" name="', adminEscape($name . '[' . $field . ']'), '" value="', adminEscape($field === 'room' ? $value : substr($value, 0, 5)), '"></label>';
    }
    echo '<button type="button" class="reg-danger" data-remove-meeting>Remove</button></div>';
}

function regSectionFields(array $section, array $instructors, array $meetings, string $prefix = ''): void
{
    $field = static fn($name) => $prefix ? "$prefix" . "[$name]" : $name;
    echo '<div class="reg-fields"><label>Section number<input type="number" required min="1" max="2147483647" name="',
        adminEscape($field('section_number')), '" value="', adminEscape($section['section_number'] ?? ''), '"></label>';
    regSelect($field('doctor_id'), 'Instructor', $instructors, $section['doctor_id'] ?? '', true);
    echo '<label>Maximum capacity<input type="number" required min="1" max="500" name="', adminEscape($field('capacity')),
        '" value="', adminEscape($section['capacity'] ?? ''), '"></label></div>';
    regMeetingEditor($field('meetings'), $meetings);
}

function regRosterRows(array $roster): array
{
    return array_map(static fn($item) => [$item['full_name'], $item['student_number'], $item['faculty_name'],
        $item['major_name'], $item['course_code'], $item['section_number'], $item['enrollment_date']], $roster);
}

function regSectionRows(array $sections, array $meetings): array
{
    return array_map(static fn($s) => [$s['course_code'], $s['course_name'], $s['section_number'], $s['instructor'],
        regScheduleText($meetings[$s['id']] ?? []), $s['capacity'], $s['registered'], $s['available'],
        number_format($s['percent'], 1) . '%', $s['status']], $sections);
}

function regWorkloadRows(array $workload): array
{
    return array_map(static fn($w) => [$w['full_name'], $w['faculty_name'], $w['department_name'], count($w['courses']),
        $w['sections'], number_format($w['minutes'] / 60, 2), $w['enrollments'], regWorkloadStatus($w)], $workload);
}

$sectionHeaders = ['Code', 'Course', 'Section', 'Instructor', 'Weekly meetings and rooms', 'Capacity', 'Registered', 'Seats left', 'Occupancy', 'Status'];
$rosterHeaders = ['Student', 'University ID', 'Faculty', 'Major', 'Course', 'Section', 'Registered at'];
$workloadHeaders = ['Instructor', 'Faculty', 'Department', 'Courses', 'Sections', 'Weekly hours', 'Enrollments', 'Status'];
$reports = ['offered' => 'Offered Courses', 'sections' => 'Course Sections', 'students' => 'Registered Students',
    'full' => 'Full Sections', 'seats' => 'Available Seats', 'workload' => 'Instructor Workload',
    'instructor' => 'Instructor Schedule', 'classroom' => 'Classroom Schedule', 'statistics' => 'Registration Statistics'];
$report = filter_input(INPUT_GET, 'report') ?? 'offered';
$report = isset($reports[$report]) ? $report : 'offered';
$reportTitle = $reports[$report] . ' Report';
$reportFilters = [];
$roomOptions = [];
foreach ($rooms as $items) {
    $roomOptions[$items[0]['room']] = $items[0]['room'];
}
foreach (array_filter($filters, static fn($v) => $v !== '') as $key => $value) {
    $labels = match ($key) {
        'faculty', 'student_faculty' => $faculties, 'department' => $departments, 'major', 'student_major' => $majors,
        'doctor' => $teachers, 'course' => $courses, default => [],
    };
    $reportFilters[] = ucfirst(str_replace('_', ' ', $key)) . ' = ' . ($labels[$value] ?? $value);
}
$reportFilters = $reportFilters ? implode(', ', $reportFilters) : 'All records';
$reportRows = [];
$reportHeaders = $sectionHeaders;
if ($view === 'reports' && $term) {
    switch ($report) {
        case 'offered':
            $reportHeaders = ['Code', 'Course', 'Credits', 'Faculties / majors', 'Sections', 'Capacity', 'Registered', 'Seats left'];
            $reportRows = array_map(static fn($c) => [$c['course_code'], $c['course_name'], $c['credit_hours'], $c['affiliations'],
                $c['sections'], $c['capacity'], $c['registered'], $c['available']], $catalog);
            break;
        case 'students':
            $reportHeaders = $rosterHeaders;
            $reportRows = regRosterRows($roster);
            break;
        case 'workload':
            $reportHeaders = $workloadHeaders;
            $reportRows = regWorkloadRows($workload);
            break;
        case 'statistics':
            $reportHeaders = ['Measure', 'Value'];
            $capacity = array_sum(array_column($sections, 'capacity'));
            $enrollments = array_sum(array_column($sections, 'registered'));
            $statuses = array_count_values(array_column($sections, 'status'));
            $reportRows = [
                ['Course registrations', $enrollments],
                ['Unique students', $analytics['unique']],
                ['Sections', count($sections)],
                ['Capacity', $capacity],
                ['Available seats', array_sum(array_column($sections, 'available'))],
                ['Occupancy', number_format($capacity ? 100 * $enrollments / $capacity : 0, 1) . '%'],
                ['Full sections', $statuses['Full'] ?? 0],
                ['Nearly full sections', $statuses['Nearly Full'] ?? 0],
                ['Empty sections', $statuses['Empty'] ?? 0],
            ];
            foreach (['Faculty', 'Department', 'Major', 'Course'] as $label) {
                foreach ($analytics[$label] as $name => $total) {
                    $reportRows[] = [$label . ' / ' . $name, $total];
                }
            }
            break;
        case 'instructor':
        case 'classroom':
            $reportHeaders = ['Day', 'Start', 'End', 'Room', 'Instructor', 'Course', 'Section'];
            foreach ($sections as $section) {
                foreach ($meetings[$section['id']] ?? [] as $m) {
                    if (($filters['day'] && $filters['day'] !== $m['day_of_week']) || ($filters['room'] && strcasecmp($filters['room'], $m['room'] ?? '') !== 0)) {
                        continue;
                    }
                    $reportRows[] = [$m['day_of_week'], $m['start_time'], $m['end_time'], $m['room'],
                        $section['instructor'], $section['course_code'], $section['section_number']];
                }
            }
            usort($reportRows, static fn($a, $b) => [array_search($a[0], REGISTRATION_DAYS), $a[1]] <=> [array_search($b[0], REGISTRATION_DAYS), $b[1]]);
            break;
        default:
            $matching = array_filter($sections, static fn($s) => match ($report) {
                'full' => $s['status'] === 'Full', 'seats' => $s['available'] > 0, default => true,
            });
            $reportRows = regSectionRows($matching, $meetings);
    }
}
if ($sectionId && $details && $view === 'sections') {
    $reportTitle = $details['course_code'] . ' Section ' . $details['section_number'] . ' Roster';
    $reportHeaders = $rosterHeaders;
    $reportRows = regRosterRows($roster);
}
if ($term && isset($_GET['export']) && ($view === 'reports' || ($view === 'sections' && $sectionId && $details))) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="registration-report.csv"');
    $out = fopen('php://output', 'w');
    foreach ([[$reportTitle], ['Academic year', $term['academic_year']], ['Semester', $term['semester']],
        ['Filters', $reportFilters], ['Generated', $term['today']], ['Matching rows', count($reportRows)], $reportHeaders, ...$reportRows] as $row) {
        $safe = array_map(static function ($value): string {
            $text = (string) $value;
            return preg_match('/^(?:[\p{Z}\s]*[=+@\-＝＋＠－]|[\t\r\n])/u', $text) ? "'" . $text : $text;
        }, $row);
        fputcsv($out, $safe, ',', '"', '');
    }
    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= adminEscape($tabs[$view]) ?> - Smart University</title>
<link rel="stylesheet" href="css/style.css">
<link rel="stylesheet" href="css/admin.css">
<link rel="stylesheet" href="css/registration-admin.css">
<script src="js/registration-admin.js" defer></script>
</head>
<body class="dashboard-page admin-portal">
<?php require __DIR__ . '/admin-navbar.php'; ?>
<main class="student-dashboard reg-page">
<section class="student-welcome admin-page-heading"><div class="student-welcome-content">
<span class="student-welcome-label">ADMIN PORTAL</span><h1>Registration Management</h1>
</div><div class="student-welcome-decoration" aria-hidden="true">&#128467;</div></section>
<nav class="reg-tabs no-print" aria-label="Registration management">
<?php foreach ($tabs as $key => $label): ?>
<a <?= $key === $view ? 'aria-current="page"' : '' ?> href="<?= adminEscape('admin-registration.php?' . http_build_query(['view' => $key, 'term' => $termId])) ?>"><?= adminEscape($label) ?></a>
<?php endforeach ?>
</nav>
<section class="admin-panel reg-panel">
<div class="reg-heading"><h2><?= adminEscape($tabs[$view]) ?></h2><a class="no-print" href="admin-semesters.php">Academic Semesters</a></div>
<form method="get" class="reg-fields no-print">
<input type="hidden" name="view" value="<?= adminEscape($view) ?>">
<?php
$yearOptions = array_values(array_unique(array_column($terms, 'academic_year')));
$termOptions = array_filter($terms, static fn($t) => $yearFilter === '' || $t['academic_year'] === $yearFilter);
regSelect('year', 'Academic year', array_combine($yearOptions, $yearOptions), $yearFilter);
regSelect('term', $view === 'copy' ? 'Target semester' : 'Academic semester', array_map('regTermLabel', $termOptions), $termId, true);
?>
<button class="admin-button">Apply semester</button>
</form>
<?php if ($error): ?><p class="reg-error" role="alert"><?= adminEscape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="reg-notice" role="status"><?= adminEscape($notice) ?></p><?php endif ?>
<?php if (!$term): ?><p>No academic semesters match this selection.</p>
<?php else: ?>
<p><strong><?= adminEscape(regTermLabel($term)) ?></strong> · Registration <?= adminEscape(strtolower($overviewStatus)) ?><?= $readonly ? ' · Read only' : '' ?></p>
<?php
$pageFilterSets = [
    'offerings' => ['faculty', 'department', 'major', 'study', 'q', 'offered'],
    'sections' => ['faculty', 'department', 'major', 'course', 'doctor', 'room', 'day', 'status', 'occupancy', 'q'],
    'schedule' => ['faculty', 'department', 'major', 'course', 'doctor', 'room', 'day'],
    'workload' => ['faculty', 'department', 'doctor'],
    'analytics' => ['faculty', 'department', 'major', 'course'],
    'reports' => match ($report) {
        'offered' => ['faculty', 'department', 'major', 'course', 'q'],
        'workload' => ['faculty', 'department', 'doctor'],
        'statistics' => ['faculty', 'department', 'major', 'course'],
        'students' => ['course', 'doctor', 'student_faculty', 'student_major', 'student_q'],
        default => ['faculty', 'department', 'major', 'course', 'doctor', 'room', 'day', 'status', 'occupancy', 'q'],
    },
];
$rosterFilters = ['student_faculty', 'student_major', 'student_q'];
$visibleFilters = $sectionId && $details ? $rosterFilters : ($pageFilterSets[$view] ?? ($view === 'students' ? $rosterFilters : []));
$optionSets = [
    'faculty' => ['Faculty', $faculties], 'department' => ['Department', $departments], 'major' => ['Major', $majors],
    'course' => ['Course', $courses], 'doctor' => ['Instructor', $teachers], 'room' => ['Classroom', $roomOptions],
    'day' => ['Meeting day', array_combine(REGISTRATION_DAYS, REGISTRATION_DAYS)],
    'status' => ['Section status', ['Available' => 'Available', 'Nearly Full' => 'Nearly Full', 'Full' => 'Full', 'Empty' => 'Empty']],
    'occupancy' => ['Occupancy', ['occupied' => 'Has registrations', 'seats' => 'Seats available', 'empty' => 'No registrations']],
    'study' => ['Study year', [1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5', 6 => '6']],
    'offered' => ['Offering status', ['yes' => 'Offered', 'no' => 'Not offered']],
    'student_faculty' => ['Student faculty', $faculties], 'student_major' => ['Student major', $majors],
];
?>
<?php if ($view === 'reports'): ?>
<form method="get" class="reg-fields no-print">
<input type="hidden" name="view" value="reports"><input type="hidden" name="term" value="<?= $termId ?>">
<?php regSelect('report', 'Report', $reports, $report, true) ?><button class="admin-button">Choose report</button>
</form>
<?php endif ?>
<?php if ($visibleFilters && !$editId && !$createCourse): ?>
<form method="get" class="reg-fields no-print">
<input type="hidden" name="view" value="<?= adminEscape($view) ?>"><input type="hidden" name="term" value="<?= $termId ?>">
<?php if ($yearFilter): ?><input type="hidden" name="year" value="<?= adminEscape($yearFilter) ?>"><?php endif ?>
<?php if ($sectionId): ?><input type="hidden" name="section" value="<?= $sectionId ?>"><?php endif ?>
<?php if ($view === 'reports'): ?><input type="hidden" name="report" value="<?= adminEscape($report) ?>"><?php endif ?>
<?php foreach ($visibleFilters as $key): ?>
    <?php if (isset($optionSets[$key])): ?>
        <?php regSelect($key, $optionSets[$key][0], $optionSets[$key][1], $filters[$key]); ?>
    <?php else: ?>
        <label><?= $key === 'q' ? 'Search' : 'Student name or University ID' ?><input maxlength="100" type="search" name="<?= adminEscape($key) ?>" value="<?= adminEscape($filters[$key]) ?>"></label>
    <?php endif ?>
<?php endforeach ?>
<button class="admin-button">Apply filters</button>
<a href="<?= adminEscape('admin-registration.php?' . http_build_query(['view' => $view, 'term' => $termId,
    ...($sectionId ? ['section' => $sectionId] : []), ...($view === 'reports' ? ['report' => $report] : [])])) ?>">Clear Filters</a>
</form>
<?php endif ?>

<?php require __DIR__ . '/registration-panels.php'; ?>
<?php endif ?>
</section></main></body></html>
