<?php
$byCourse = [];
$suggestions = [];
$nearlyFull = [];
foreach ($sections as $s) {
    $byCourse[$s['course_id']][] = $s;
    $label = $s['course_name'] . ', section ' . $s['section_number'];
    if ($s['status'] === 'Nearly Full') {
        $nearlyFull[] = $s;
        $suggestions[] = $label . ' is nearly full. Review capacity or consider opening another section.';
    }
    if ($s['capacity'] > 0 && $s['percent'] <= 15) {
        $suggestions[] = $label . ' has ' . $s['registered'] . ' of ' . $s['capacity'] . ' seats occupied. Review whether this section is needed.';
    }
}
$highDemand = [];
foreach ($byCourse as $courseId => $group) {
    if (min(array_column($group, 'percent')) >= 90) {
        $highDemand[$courseId] = $group[0];
        $suggestions[] = 'All ' . $group[0]['course_name'] . ' sections are full or nearly full. Consider opening another section.';
    }
}
foreach ($workload as $teacher) {
    if (regWorkloadStatus($teacher) === 'Above configured limit') {
        $suggestions[] = $teacher['full_name'] . ' exceeds the configured weekly workload. Consider another eligible instructor.';
    }
}
$slotSuggestions = [];
if ($highDemand && $rooms) {
    $fixed = [];
    foreach ($sections as $s) {
        array_push($fixed, ...array_map(static fn($m) => $m + ['doctor_id' => $s['doctor_id']], $meetings[$s['id']] ?? []));
    }
    $permissions = [];
    foreach (adminQuery($pdo, registrationInstructorSql() . ' ORDER BY u.full_name') as $row) {
        $permissions[$row['course_id']][] = $row;
    }
    foreach ($highDemand as $courseId => $s) {
        $pattern = $meetings[$s['id']][0] ?? null;
        if (!$pattern) {
            continue;
        }
        $minutes = static fn($time) => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        $clock = static fn($value) => sprintf('%02d:%02d', intdiv($value, 60), $value % 60);
        $length = $minutes($pattern['end_time']) - $minutes($pattern['start_time']);
        if ($length < 1) {
            continue;
        }
        $starts = array_unique(array_map(static fn($m) => $minutes($m['start_time']), $fixed));
        sort($starts);
        foreach ($permissions[$courseId] ?? [] as $teacher) {
            $limit = registrationLimit('PORTAL_WEEKLY_TEACHING_HOURS');
            if ($limit && ($workload[$teacher['id']]['minutes'] ?? 0) + $length > $limit * 60) {
                continue;
            }
            foreach ($starts as $start) {
                if ($start + $length >= 1440) {
                    continue;
                }
                $window = ['day_of_week' => $pattern['day_of_week'], 'start_time' => $clock($start), 'end_time' => $clock($start + $length)];
                $busy = array_filter($fixed, static fn($m) => (int) $m['doctor_id'] === (int) $teacher['id'] && registrationOverlap($window, $m));
                if ($busy) {
                    continue;
                }
                foreach ($rooms as $roomMeetings) {
                    if (!array_filter($roomMeetings, static fn($m) => registrationOverlap($window, $m))) {
                        $slotSuggestions[] = [$s['course_code'], $teacher['full_name'], $window['day_of_week'], $window['start_time'],
                            $window['end_time'], $roomMeetings[0]['room']];
                        continue 3;
                    }
                }
            }
        }
    }
}
?>
<?php if (!$suggestions): ?><p class="reg-empty">No recommendations for this semester.</p><?php endif ?>
<ul class="reg-results"><?php foreach ($suggestions as $suggestion): ?><li><?= adminEscape($suggestion) ?></li><?php endforeach ?></ul>
<h3>Candidate meeting times</h3>
<p>These suggestions use recorded classroom schedules and active instructor permissions. Each suggestion is for one meeting.</p>
<?php regTable(['Course', 'Instructor', 'Day', 'Start', 'End', 'Room'], $slotSuggestions); ?>
