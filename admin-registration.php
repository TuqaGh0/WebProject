<?php
require_once __DIR__ . '/config/admin-tools.php';
require_once __DIR__ . '/config/registration-admin.php';

$tabs = [
    'overview' => 'Overview', 'offerings' => 'Course Offerings', 'sections' => 'Sections Management',
    'schedule' => 'Master Schedule', 'students' => 'Student Registrations', 'workload' => 'Instructor Workload',
    'analytics' => 'Registration Analytics', 'recommendations' => 'Smart Recommendations',
    'reports' => 'Reports', 'copy' => 'Copy Previous Semester',
];
$view = filter_input(INPUT_GET, 'view');
$view = isset($tabs[$view]) ? $view : 'overview';
$terms = adminQuery($pdo, 'SELECT a.*, CURRENT_DATE() AS today, ' . academicRegistrationCondition() . ' AS can_register
    FROM academic_semesters a ORDER BY is_active DESC, start_date DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
$terms = array_column($terms, null, 'id');
$termId = (int) filter_input(INPUT_GET, 'term', FILTER_VALIDATE_INT);
$yearFilter = filter_input(INPUT_GET, 'year') ?? '';
if (!$termId || !isset($terms[$termId]) || ($yearFilter !== '' && $terms[$termId]['academic_year'] !== $yearFilter)) {
    $eligibleTerms = array_filter($terms, static fn($item) => $yearFilter === '' || $item['academic_year'] === $yearFilter);
    $termId = (int) array_key_first($eligibleTerms);
}
$term = $terms[$termId] ?? null;
$readonly = !$term || $term['archived_at'] || ($term['end_date'] && $term['end_date'] < $term['today']);
$notice = $_SESSION['admin_registration_notice'] ?? '';
unset($_SESSION['admin_registration_notice']);
$error = '';
$saveNotice = 'Registration changes saved.';
$copyPreview = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireToken();
    try {
        $pdo->beginTransaction();
        $locked = registrationTerm($pdo, $termId);
        $action = $_POST['action'] ?? '';
        switch ($action) {
            case 'offer':
                $coursesToOffer = $_POST['courses'] ?? [];
                if (!is_array($coursesToOffer) || !$coursesToOffer || count($coursesToOffer) > 100) {
                    throw new DomainException('Select up to 100 courses to offer.');
                }
                foreach (array_unique(array_map('registrationId', $coursesToOffer)) as $id) {
                    registrationOffer($pdo, $locked, $id);
                }
                break;
            case 'remove':
                $course = registrationId($_POST['course_id'] ?? null);
                $offering = adminQuery($pdo, 'SELECT * FROM course_offerings WHERE semester_id = ? AND course_id = ? FOR UPDATE',
                    [$termId, $course])->fetch(PDO::FETCH_ASSOC);
                if (!$offering) {
                    throw new DomainException('Offering not found.');
                }
                $ids = adminQuery($pdo, 'SELECT id FROM course_sections WHERE semester = ? AND academic_year = ? AND course_id = ?',
                    [$locked['semester'], $locked['academic_year'], $course])->fetchAll(PDO::FETCH_COLUMN);
                foreach ($ids as $id) {
                    registrationDeleteSection($pdo, $locked, (int) $id);
                }
                adminQuery($pdo, 'DELETE FROM course_offerings WHERE id = ?', [$offering['id']]);
                adminAudit($pdo, 'remove', 'course_offerings', (int) $offering['id'], $offering, null);
                break;
            case 'save':
                $id = empty($_POST['section_id']) ? null : registrationId($_POST['section_id']);
                registrationSaveSection($pdo, $locked, $_POST, $id);
                $limit = registrationLimit('PORTAL_WEEKLY_TEACHING_HOURS');
                if ($limit !== null) {
                    $seconds = adminQuery($pdo, 'SELECT COALESCE(SUM(TIME_TO_SEC(m.end_time) - TIME_TO_SEC(m.start_time)), 0)
                        FROM course_sections s JOIN section_meetings m ON m.section_id = s.id
                        WHERE s.doctor_id = ? AND s.semester = ? AND s.academic_year = ?',
                        [registrationId($_POST['doctor_id']), $locked['semester'], $locked['academic_year']])->fetchColumn();
                    if ($seconds > $limit * 3600) {
                        $saveNotice .= " The instructor exceeds the configured weekly limit of $limit hours.";
                    }
                }
                break;
            case 'delete':
                registrationDeleteSection($pdo, $locked, registrationId($_POST['section_id'] ?? null));
                break;
            case 'register':
            case 'drop':
            case 'transfer':
                $reason = $_POST['reason'] ?? '';
                if (!is_string($reason) || trim($reason) === '' || strlen($reason) > 500) {
                    throw new DomainException('Enter a reason of up to 500 characters.');
                }
                [$before, $after] = registrationChange($pdo, $locked, $action, registrationId($_POST['student_id'] ?? null),
                    registrationId($_POST['section_id'] ?? null),
                    $action === 'transfer' ? registrationId($_POST['target_id'] ?? null) : null);
                adminAudit($pdo, $action, 'enrollments', (int) ($after['id'] ?? $before['id']), $before,
                    ['registration' => $after, 'reason' => trim($reason)]);
                break;
            case 'preview_copy':
            case 'copy':
                $sourceId = registrationId($_POST['source'] ?? null);
                if ($sourceId === $termId || !isset($terms[$sourceId])) {
                    throw new DomainException('Select a different source semester.');
                }
                $source = $terms[$sourceId];
                $selected = $_POST['copy_courses'] ?? [];
                $items = $_POST['copy_sections'] ?? [];
                if (!is_array($selected) || !is_array($items) || count($selected) > 100 || count($items) > 100
                    || (!$selected && !array_filter($items, static fn($item) => !empty($item['include'])))) {
                    throw new DomainException('Select at least one offering or section, with up to 100 of each per copy.');
                }
                $draft = hash('sha256', serialize([$termId, $sourceId, $selected, $items]));
                if ($action === 'copy' && !hash_equals($_SESSION['registration_copy_draft'] ?? '', $draft)) {
                    throw new DomainException('Validate the current copy preview before confirming.');
                }
                unset($_SESSION['registration_copy_draft']);
                $copied = [];
                $failed = false;
                foreach (array_unique(array_map('registrationId', $selected)) as $courseId) {
                    if (!adminQuery($pdo, 'SELECT 1 FROM course_offerings WHERE semester_id = ? AND course_id = ?',
                        [$sourceId, $courseId])->fetchColumn()) {
                        throw new DomainException('A selected offering is missing from the source semester.');
                    }
                    $existing = adminQuery($pdo, 'SELECT 1 FROM course_offerings WHERE semester_id = ? AND course_id = ?',
                        [$termId, $courseId])->fetchColumn();
                    registrationOffer($pdo, $locked, $courseId, true);
                    $copyPreview[] = ['Course ID ' . $courseId, $existing ? 'Existing target offering will be reused' : 'Ready'];
                }
                foreach ($items as $sourceSectionId => $item) {
                    if (empty($item['include'])) {
                        continue;
                    }
                    $original = adminQuery($pdo, 'SELECT s.course_id, c.course_code FROM course_sections s JOIN courses c ON c.id = s.course_id
                        WHERE s.id = ? AND s.semester = ? AND s.academic_year = ?',
                        [registrationId($sourceSectionId), $source['semester'], $source['academic_year']])->fetch(PDO::FETCH_ASSOC);
                    if (!$original) {
                        throw new DomainException('A selected section is missing from the source semester.');
                    }
                    $pdo->exec('SAVEPOINT registration_copy_item');
                    $label = $original['course_code'] . ' section ' . ($item['section_number'] ?? '');
                    try {
                        registrationOffer($pdo, $locked, (int) $original['course_id'], true);
                        $item['course_id'] = $original['course_id'];
                        $copied[] = registrationSaveSection($pdo, $locked, $item, null);
                        $copyPreview[] = [$label, 'Ready'];
                    } catch (DomainException $e) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT registration_copy_item');
                        $failed = true;
                        $copyPreview[] = [$label, $e->getMessage()];
                    }
                }
                if ($failed || $action === 'preview_copy') {
                    $pdo->rollBack();
                    if (!$failed) {
                        $_SESSION['registration_copy_draft'] = $draft;
                    }
                    $notice = $failed ? 'Resolve the conflicts before copying.' : 'Validation passed. Confirm the copy to save it.';
                    break;
                }
                adminAudit($pdo, 'copy', 'academic_semesters', $termId, null,
                    ['source_semester_id' => $sourceId, 'courses' => $selected, 'sections' => $copied]);
                break;
            default:
                throw new DomainException('Invalid registration action.');
        }
        if ($pdo->inTransaction()) {
            $pdo->commit();
            $_SESSION['admin_registration_notice'] = $saveNotice;
            $params = ['term' => $termId, 'view' => $view];
            if (!empty($_GET['section']) && $action !== 'delete') {
                $params['section'] = (int) $_GET['section'];
            }
            header('Location: admin-registration.php?' . http_build_query($params), true, 303);
            exit;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!$e instanceof DomainException) {
            error_log('Admin registration: ' . $e->getMessage());
        }
        $error = $e instanceof DomainException ? $e->getMessage() : 'The operation could not be completed. Check whether the record has linked academic data and try again.';
    }
}

require __DIR__ . '/config/registration-data.php';
require __DIR__ . '/config/registration-view.php';
