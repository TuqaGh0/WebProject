<?php if ($view === 'overview'): ?>
<dl class="admin-dashboard-stats">
<?php foreach ([
    'Academic year' => $term['academic_year'], 'Semester' => $term['semester'], 'Registration status' => $overviewStatus,
    'Registration starts' => $term['registration_start'] ?: 'No start date', 'Registration ends' => $term['registration_end'] ?: 'No end date',
    'Offered courses' => $counts['offered'], 'Sections' => $counts['sections'], 'Unique registered students' => $counts['unique'],
    'Assigned instructors' => $counts['instructors'], 'Available seats' => $counts['available'], 'Occupied seats' => $counts['registrations'],
    'Full sections' => $counts['full'], 'Empty sections' => $counts['empty'], 'Overall occupancy' => number_format($counts['occupancy'], 1) . '%',
] as $label => $value): ?>
<div><dt><?= adminEscape($label) ?></dt><dd><?= adminEscape($value) ?></dd></div>
<?php endforeach ?>
</dl>
<?php if (!$counts['offered']): ?><p class="reg-empty">No courses have been offered for this semester.</p><?php endif ?>

<?php elseif ($view === 'offerings'): ?>
<p><?= $catalogTotal ?> matching catalog courses</p>
<?php if (!$readonly): ?>
<form id="bulk-offer" method="post"><?php regFormToken() ?><input type="hidden" name="action" value="offer">
<button class="admin-button">Offer selected courses</button></form>
<?php endif ?>
<div class="registration-scroll"><table class="registration-table">
<thead><tr><th>Course</th><th>Credits</th><th>Faculties / majors</th><th>Sections</th><th>Capacity</th><th>Registered</th><th>Seats left</th><th>Status</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach ($catalog as $c): ?>
<tr><td><?php if (!$readonly && !$c['offering_id']): ?><input form="bulk-offer" type="checkbox" name="courses[]" value="<?= (int) $c['id'] ?>" aria-label="Select <?= adminEscape($c['course_code']) ?>"><?php endif ?>
<strong><?= adminEscape($c['course_code']) ?></strong> <?= adminEscape($c['course_name']) ?></td>
<td><?= (int) $c['credit_hours'] ?></td><td><?= adminEscape($c['affiliations'] ?: 'Unassigned') ?></td>
<td><?= (int) $c['sections'] ?></td><td><?= (int) $c['capacity'] ?></td><td><?= (int) $c['registered'] ?></td><td><?= (int) $c['available'] ?></td>
<td><?= $c['offering_id'] ? 'Offered' : 'Not offered' ?></td><td>
<?php if ($c['offering_id']): ?>
<a href="admin-registration.php?view=sections&amp;term=<?= $termId ?>&amp;course=<?= (int) $c['id'] ?>">View sections</a>
<?php if (!$readonly): ?>
<form method="post" data-confirm="Remove this offering and its unprotected sections?"><?php regFormToken() ?>
<input type="hidden" name="course_id" value="<?= (int) $c['id'] ?>"><button class="reg-danger" name="action" value="remove">Remove offering</button></form>
<?php endif ?>
<?php elseif (!$readonly): ?>
<form method="post"><?php regFormToken() ?><input type="hidden" name="courses[]" value="<?= (int) $c['id'] ?>"><button class="admin-button" name="action" value="offer">Offer</button></form>
<?php endif ?>
</td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php if (!$catalog): ?><p class="reg-empty">No catalog courses match these filters.</p><?php endif ?>
<?php regPaginator($catalogTotal, $page) ?>

<?php elseif ($view === 'sections' && $sectionId): ?>
<p><a href="<?= adminEscape(regUrl(['section' => '', 'page' => '', 'print' => ''])) ?>">Back to sections</a></p>
<?php if (!$details): ?><p class="reg-empty">Section unavailable in this semester.</p>
<?php else: ?>
<h3><?= adminEscape($details['course_code'] . ' ' . $details['course_name'] . ' · Section ' . $details['section_number']) ?></h3>
<p><?= adminEscape($details['instructor'] ?: 'Unassigned instructor') ?> · <?= (int) $details['credit_hours'] ?> credits</p>
<p>Capacity <?= (int) $details['capacity'] ?> · Registered <?= (int) $details['registered'] ?> · Seats left <?= (int) $details['available'] ?></p>
<p><?php regMeter($details) ?></p>
<h4>Weekly meetings</h4>
<?php regTable(['Day', 'Start', 'End', 'Room'], array_map(static fn($m) => [$m['day_of_week'], $m['start_time'], $m['end_time'], $m['room']], $meetings[$sectionId] ?? [])); ?>
<h4>Registered students</h4>
<p><?= $rosterTotal ?> matching registrations</p>
<div class="reg-actions no-print">
<a href="<?= adminEscape(regUrl(['export' => 'csv'])) ?>">Download roster CSV</a>
<a href="<?= adminEscape(regUrl(['print' => 1])) ?>">Show complete roster for printing</a>
<button class="admin-button" data-print type="button">Print / Save PDF</button>
</div>
<?php if (isset($_GET['print'])): ?><p>Filters <?= adminEscape($reportFilters) ?> · Generated <?= adminEscape($term['today']) ?></p><?php endif ?>
<?php regTable($rosterHeaders, regRosterRows($roster)); ?>
<?php if (!isset($_GET['print'])) { regPaginator($rosterTotal, $page); } ?>
<?php endif ?>

<?php elseif ($view === 'sections'): ?>
<?php if (!$readonly && !$editId && !$createCourse): ?>
<form class="reg-fields" method="get">
<input type="hidden" name="view" value="sections"><input type="hidden" name="term" value="<?= $termId ?>">
<?php regSelect('create', 'Offered course', $courses, $filters['course'], true); ?>
<button class="admin-button">Create Section</button>
</form>
<?php endif ?>
<?php if (!$readonly && (($editId && $details) || (!$editId && isset($courses[$createCourse])))):
    $courseId = $editId ? (int) $details['course_id'] : $createCourse;
    $instructors = adminQuery($pdo, 'SELECT authorized.id, authorized.full_name FROM (' . registrationInstructorSql() .
        ') authorized WHERE authorized.course_id = ? ORDER BY authorized.full_name', [$courseId])->fetchAll(PDO::FETCH_KEY_PAIR);
    $submitted = ($_POST['action'] ?? '') === 'save' ? $_POST : [];
    $sectionInput = $submitted ?: $details;
    $editorMeetings = $submitted['meetings'] ?? ($meetings[$editId] ?? []);
?>
<h3><?= $editId ? 'Edit Section' : 'Create Section' ?></h3>
<p><?= adminEscape($courses[$courseId] ?? '') ?> · <?= adminEscape(regTermLabel($term)) ?></p>
<?php if (!$instructors): ?><p class="reg-error">No active instructor has eligible course permission.</p><?php endif ?>
<form method="post" data-section-editor>
<?php regFormToken() ?>
<input type="hidden" name="course_id" value="<?= $courseId ?>"><input type="hidden" name="section_id" value="<?= $editId ?>">
<?php regSectionFields($sectionInput, $instructors, $editorMeetings); ?>
<button class="admin-button" type="button" data-preview>Preview Section</button>
<div class="reg-preview" data-preview-panel hidden>
<h4>Section preview</h4><p><?= adminEscape($courses[$courseId] ?? '') ?> · <?= adminEscape(regTermLabel($term)) ?></p>
<p data-summary></p><ul data-meeting-summary></ul>
<button class="admin-button" name="action" value="save">Save Section</button>
</div>
<noscript><button class="admin-button" name="action" value="save">Save Section</button></noscript>
</form>
<p><a href="<?= adminEscape(regUrl(['edit' => '', 'create' => ''])) ?>">Back to sections</a></p>
<?php else: ?>
<p><?= count($sections) ?> matching sections</p>
<?php if (!$sections): ?><p class="reg-empty">No sections match these filters.</p><?php else: ?>
<div class="registration-scroll"><table class="registration-table">
<thead><tr><th>Course</th><th>Section</th><th>Instructor</th><th>Weekly meetings and rooms</th><th>Capacity</th><th>Registered</th><th>Seats left</th><th>Occupancy</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach (array_slice($sections, ($page - 1) * 30, 30, true) as $s): ?>
<tr><td><strong><?= adminEscape($s['course_code']) ?></strong> <?= adminEscape($s['course_name']) ?></td>
<td><?= adminEscape($s['section_number']) ?></td><td><?= adminEscape($s['instructor'] ?: 'Unassigned') ?></td>
<td><?= nl2br(adminEscape(regScheduleText($meetings[$s['id']] ?? []))) ?></td>
<td><?= (int) $s['capacity'] ?></td><td><?= (int) $s['registered'] ?></td><td><?= $s['available'] ?></td>
<td><?php regMeter($s) ?></td><td><div class="reg-actions">
<a href="<?= adminEscape(regUrl(['section' => $s['id'], 'page' => ''])) ?>">View Details</a>
<?php if (!$readonly): ?>
<a href="<?= adminEscape(regUrl(['edit' => $s['id'], 'page' => ''])) ?>">Edit</a>
<form method="post" data-confirm="Delete this section?"><?php regFormToken() ?>
<input type="hidden" name="section_id" value="<?= (int) $s['id'] ?>"><button class="reg-danger" name="action" value="delete">Delete</button></form>
<?php endif ?>
</div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php regPaginator(count($sections), $page) ?>
<?php endif ?>
<?php endif ?>

<?php elseif ($view === 'schedule'): ?>
<div class="reg-actions no-print"><button class="admin-button" type="button" data-print>Print / Save PDF</button></div>
<?php
$days = $filters['day'] ? [$filters['day']] : REGISTRATION_DAYS;
$slots = [];
foreach ($sections as $s) {
    foreach ($meetings[$s['id']] ?? [] as $m) {
        if (!in_array($m['day_of_week'], $days, true) || ($filters['room'] && strcasecmp($filters['room'], $m['room'] ?? '') !== 0)) {
            continue;
        }
        $slots[substr($m['start_time'], 0, 5)][$m['day_of_week']][] = [$s, $m];
    }
}
ksort($slots);
?>
<?php if (!$slots): ?><p class="reg-empty">No meetings match these filters.</p><?php else: ?>
<div class="registration-scroll"><table class="registration-table reg-calendar">
<thead><tr><th scope="col">Start</th><?php foreach ($days as $day): ?><th scope="col"><?= adminEscape($day) ?></th><?php endforeach ?></tr></thead>
<tbody>
<?php foreach ($slots as $time => $byDay): ?>
<tr><th scope="row"><?= adminEscape($time) ?></th>
<?php foreach ($days as $day): ?><td>
<?php foreach ($byDay[$day] ?? [] as [$s, $m]): ?>
<a class="reg-event" data-color="<?= (int) $s['course_id'] % 5 ?>" href="admin-registration.php?view=sections&amp;term=<?= $termId ?>&amp;section=<?= (int) $s['id'] ?>">
<strong><?= adminEscape($s['course_code'] . ' · ' . $s['section_number']) ?></strong>
<span><?= adminEscape($s['instructor'] ?: 'Unassigned') ?></span><span><?= adminEscape($m['room'] ?: 'Room unassigned') ?></span>
<span><?= adminEscape($time . '–' . substr($m['end_time'], 0, 5)) ?></span></a>
<?php endforeach ?></td><?php endforeach ?></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<h3>Classroom Availability</h3>
<p>Rooms are drawn from the selected semester’s recorded meetings.</p>
<?php
$availabilityDay = filter_input(INPUT_GET, 'availability_day') ?? '';
$start = filter_input(INPUT_GET, 'start') ?? '';
$end = filter_input(INPUT_GET, 'end') ?? '';
?>
<form method="get" class="reg-fields no-print">
<input type="hidden" name="view" value="schedule"><input type="hidden" name="term" value="<?= $termId ?>">
<?php regSelect('availability_day', 'Day', array_combine(REGISTRATION_DAYS, REGISTRATION_DAYS), $availabilityDay, true); ?>
<label>Start time<input required type="time" name="start" value="<?= adminEscape($start) ?>"></label>
<label>End time<input required type="time" name="end" value="<?= adminEscape($end) ?>"></label>
<button class="admin-button">Check rooms</button>
</form>
<?php if ($availabilityDay):
    if (!in_array($availabilityDay, REGISTRATION_DAYS, true) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $end) || $start >= $end): ?>
<p class="reg-error">Choose a valid day and increasing times.</p>
<?php else:
    $window = ['day_of_week' => $availabilityDay, 'start_time' => $start, 'end_time' => $end];
    $roomRows = [];
    foreach ($rooms as $roomMeetings) {
        $busy = array_filter($roomMeetings, static fn($m) => registrationOverlap($window, $m));
        $roomRows[] = [$roomMeetings[0]['room'], $busy ? 'Occupied' : 'Available', implode("\n", array_map('registrationMeetingLabel', $busy))];
    }
    regTable(['Room', 'Status', 'Occupying sections'], $roomRows);
endif; endif; ?>

<?php elseif ($view === 'students'): ?>
<form method="get" class="reg-fields no-print">
<input type="hidden" name="view" value="students"><input type="hidden" name="term" value="<?= $termId ?>">
<label>Find a student<input name="lookup" type="search" required maxlength="100" value="<?= adminEscape($studentLookup ?? '') ?>"></label>
<button class="admin-button">Find student</button>
</form>
<?php if (!empty($studentLookup)): ?>
<?php if (!$studentMatches): ?><p class="reg-empty">No students match that search.</p><?php endif ?>
<ul class="reg-results">
<?php foreach ($studentMatches as $student): ?>
<li><a href="<?= adminEscape(regUrl(['student' => $student['id'], 'page' => ''])) ?>"><?= adminEscape($student['full_name'] . ' · ' . $student['student_number']) ?></a><?= $student['is_active'] ? '' : ' · Inactive' ?></li>
<?php endforeach ?>
</ul>
<?php endif ?>
<?php if ($studentRecord): ?>
<h3><?= adminEscape($studentRecord['full_name'] . ' · ' . $studentRecord['student_number']) ?></h3>
<p><?= array_sum(array_column($studentSchedule, 'credit_hours')) ?> registered credit hours</p>
<?php regTable(['Course', 'Section', 'Credits', 'Weekly schedule'], array_map(static fn($s) => [$s['course_code'] . ' ' . $s['course_name'],
    $s['section_number'], $s['credit_hours'], regScheduleText($meetings[$s['id']] ?? [])], $studentSchedule)); ?>
<?php if ($term['can_register']): ?>
<?php
$choices = [];
foreach ($sections as $s) {
    $choices[$s['id']] = $s['course_code'] . ' · ' . $s['section_number'] . ' (' . $s['available'] . ' seats left)';
}
$registeredChoices = array_intersect_key($choices, array_flip(array_column($studentSchedule, 'id')));
?>
<form method="post" class="reg-fields">
<?php regFormToken(); ?>
<input type="hidden" name="student_id" value="<?= (int) $studentRecord['id'] ?>">
<?php regSelect('section_id', 'Section to register in', $choices, '', true); ?>
<label>Reason<input name="reason" required maxlength="500"></label>
<button class="admin-button" name="action" value="register">Register student</button>
</form>
<?php foreach ($studentSchedule as $s): ?>
<div class="reg-operation"><strong><?= adminEscape($s['course_code'] . ' · ' . $s['section_number']) ?></strong>
<form method="post" class="reg-fields" data-confirm="Drop this student from the section?">
<?php regFormToken(); ?><input type="hidden" name="student_id" value="<?= (int) $studentRecord['id'] ?>">
<input type="hidden" name="section_id" value="<?= (int) $s['id'] ?>">
<label>Reason<input name="reason" required maxlength="500"></label>
<button class="reg-danger" name="action" value="drop">Drop registration</button>
</form>
<?php $targets = array_filter($choices, static fn($id) => (int) $id !== (int) $s['id'] &&
    $sections[$id]['course_code'] === $s['course_code'], ARRAY_FILTER_USE_KEY); ?>
<?php if ($targets): ?>
<form method="post" class="reg-fields" data-confirm="Transfer this student to the selected section?">
<?php regFormToken(); ?><input type="hidden" name="student_id" value="<?= (int) $studentRecord['id'] ?>">
<input type="hidden" name="section_id" value="<?= (int) $s['id'] ?>">
<?php regSelect('target_id', 'Transfer destination', $targets, '', true); ?>
<label>Reason<input name="reason" required maxlength="500"></label>
<button class="admin-button" name="action" value="transfer">Transfer student</button>
</form>
<?php endif ?>
</div>
<?php endforeach ?>
<?php endif ?>
<?php endif ?>
<h3>Semester registrations</h3>
<p><?= $rosterTotal ?> matching registrations</p>
<?php if (!$roster): ?><p class="reg-empty">No matching registrations.</p><?php endif ?>
<ul class="reg-results">
<?php foreach ($roster as $item): ?>
<li><a href="<?= adminEscape(regUrl(['student' => $item['student_id']])) ?>"><?= adminEscape($item['full_name']) ?></a>
<span><?= adminEscape(implode(' · ', array_filter([$item['student_number'], $item['faculty_name'], $item['major_name'], $item['course_code'], 'Section ' . $item['section_number']]))) ?></span></li>
<?php endforeach ?>
</ul>
<?php regPaginator($rosterTotal, $page) ?>

<?php elseif ($view === 'workload'): ?>
<?php $hoursLimit = registrationLimit('PORTAL_WEEKLY_TEACHING_HOURS'); ?>
<p><?= $hoursLimit ? adminEscape('Configured weekly limit: ' . $hoursLimit . ' hours.') : 'No weekly teaching limit is configured.' ?></p>
<?php regTable($workloadHeaders, regWorkloadRows($workload)); ?>
<div class="reg-actions">
<?php foreach ($workload as $w): if (!$w['sections']) { continue; } ?>
<a href="admin-registration.php?view=schedule&amp;term=<?= $termId ?>&amp;doctor=<?= (int) $w['id'] ?>">View schedule for <?= adminEscape($w['full_name']) ?></a>
<?php endforeach ?>
</div>

<?php elseif ($view === 'analytics'): ?>
<?php
$statusCount = array_count_values(array_column($sections, 'status'));
$filteredCapacity = array_sum(array_column($sections, 'capacity'));
$filteredEnrollments = array_sum(array_column($sections, 'registered'));
$filteredAvailable = array_sum(array_column($sections, 'available'));
$filteredPercent = $filteredCapacity ? 100 * $filteredEnrollments / $filteredCapacity : 0;
?>
<dl class="admin-dashboard-stats">
<?php foreach (['Registrations' => $filteredEnrollments, 'Unique students' => $analytics['unique'],
    'Full sections' => $statusCount['Full'] ?? 0, 'Nearly full sections' => $statusCount['Nearly Full'] ?? 0,
    'Empty sections' => $statusCount['Empty'] ?? 0, 'Available seats' => $filteredAvailable,
    'Occupancy' => number_format($filteredPercent, 1) . '%'] as $label => $value): ?>
<div><dt><?= adminEscape($label) ?></dt><dd><?= adminEscape($value) ?></dd></div>
<?php endforeach ?>
</dl>
<h3>Registrations by semester</h3>
<?php regTable(['Academic year', 'Semester', 'Registrations', 'Unique students'], $termTotals); ?>
<div class="reg-charts">
<?php foreach (['Faculty', 'Department', 'Major', 'Course'] as $group): ?>
<section><h3>Registrations by <?= adminEscape(strtolower($group)) ?></h3>
<?php if (!$analytics[$group]): ?><p class="reg-empty">No matching data.</p><?php endif ?>
<?php $max = max([1, ...array_values($analytics[$group])]); ?>
<?php foreach ($analytics[$group] as $label => $total): ?>
<div class="reg-bar"><span><?= adminEscape($label) ?></span><progress max="<?= (int) $max ?>" value="<?= (int) $total ?>" aria-label="<?= adminEscape($label) ?>"></progress><strong><?= (int) $total ?></strong></div>
<?php endforeach ?>
</section>
<?php endforeach ?>
</div>
<?php if ($analytics['Course']): ?>
<p>Highest enrollment <strong><?= adminEscape(array_key_first($analytics['Course'])) ?></strong>
 · Lowest enrollment <strong><?= adminEscape(array_key_last($analytics['Course'])) ?></strong></p>
<?php endif ?>
<h3>Section occupancy</h3>
<?php regTable($sectionHeaders, regSectionRows(array_slice($sections, ($page - 1) * 30, 30), $meetings)); regPaginator(count($sections), $page); ?>

<?php elseif ($view === 'recommendations'): ?>
<?php require __DIR__ . '/registration-recommendations.php'; ?>

<?php elseif ($view === 'reports'): ?>
<h3><?= adminEscape($reportTitle) ?></h3>
<p>Filters <?= adminEscape($reportFilters) ?><br>Generated <?= adminEscape($term['today']) ?> · <?= count($reportRows) ?> matching rows</p>
<div class="reg-actions no-print">
<a href="<?= adminEscape(regUrl(['export' => 'csv'])) ?>">Download CSV</a>
<button class="admin-button" type="button" data-print>Print / Save PDF</button>
</div>
<?php regTable($reportHeaders, $reportRows); ?>

<?php elseif ($view === 'copy'): ?>
<?php if ($readonly): ?><p>Select an upcoming or running target semester to copy offerings.</p>
<?php else: ?>
<form method="get" class="reg-fields">
<input type="hidden" name="view" value="copy"><input type="hidden" name="term" value="<?= $termId ?>">
<?php regSelect('source', 'Source semester', array_map('regTermLabel', array_diff_key($terms, [$termId => true])), $sourceId, true); ?>
<button class="admin-button">Load source</button>
</form>
<?php if ($sourceTerm && $sourceId !== $termId): ?>
<?php if ($copyPreview): ?><h3>Validation results</h3><?php regTable(['Proposed item', 'Result'], $copyPreview); endif ?>
<?php
$instructorsByCourse = [];
foreach (adminQuery($pdo, registrationInstructorSql() . ' ORDER BY u.full_name') as $row) {
    $instructorsByCourse[$row['course_id']][$row['id']] = $row['full_name'];
}
$selected = $_POST['copy_courses'] ?? [];
$copyInputs = $_POST['copy_sections'] ?? [];
?>
<form method="post" data-copy-editor>
<?php regFormToken(); ?>
<input type="hidden" name="source" value="<?= $sourceId ?>">
<h3>Course offerings</h3>
<?php if (!$copyCourses): ?><p class="reg-empty">There are no offerings in the source semester.</p><?php endif ?>
<div class="reg-checks">
<?php foreach ($copyCourses as $id => $label): ?>
<label><input type="checkbox" name="copy_courses[]" value="<?= (int) $id ?>" <?= in_array((string) $id, (array) $selected, true) ? 'checked' : '' ?>> <?= adminEscape($label) ?></label>
<?php endforeach ?>
</div>
<h3>Sections</h3>
<?php if (!$copySections): ?><p class="reg-empty">There are no sections in the source semester.</p><?php endif ?>
<?php foreach ($copySections as $s):
    $id = (int) $s['id'];
    $input = $copyInputs[$id] ?? [];
    $prefix = 'copy_sections[' . $id . ']';
?>
<details class="reg-operation" data-copy-item <?= !empty($input['include']) ? 'open' : '' ?>>
<summary><?= adminEscape($s['course_code'] . ' · Section ' . $s['section_number']) ?></summary>
<label><input type="checkbox" name="<?= adminEscape($prefix) ?>[include]" value="1" data-copy-include <?= !empty($input['include']) ? 'checked' : '' ?>> Copy this section</label>
<fieldset data-copy-fields>
<?php regSectionFields($input ?: $s, $instructorsByCourse[$s['course_id']] ?? [], $input['meetings'] ?? ($meetings[$id] ?? []), $prefix); ?>
</fieldset>
</details>
<?php endforeach ?>
<div class="reg-actions">
<button class="admin-button" name="action" value="preview_copy">Validate preview</button>
<?php if ($copyPreview && $notice === 'Validation passed. Confirm the copy to save it.'): ?>
<button class="admin-button" name="action" value="copy" data-copy-confirm>Confirm copy</button>
<?php endif ?>
</div>
</form>
<?php endif ?>
<?php endif ?>
<?php endif ?>
