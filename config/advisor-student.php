<?php
require_once __DIR__ . '/academic-semester.php';

function advisorStudentIntent(string $question): ?string
{
    $question = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $question);
    $question = strtr($question, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
    $isCourseQuestion = preg_match('/\b(courses?|classes?|subjects?)\b|مساق|مواد|مادة|مقرر|كورس/iu', $question);
    if ($isCourseQuestion && preg_match('/\b(next|register|recommend|suggest|take|enroll|should)\b|القادم|الجاي|المقبل|سجل|نزل|نصح|اقترح|اختار|اخذ/iu', $question)) {
        return 'recommend';
    }
    if (preg_match('/ساع(?:ة|ات)|\b(credits?|credit hours)\b/iu', $question)
        && preg_match('/\b(my|i|remaining|left|earned|completed)\b|لي|باقي|ضل|اكملت|انهيت|خلصت|متبقي|مكتسب|مجتاز/iu', $question)) {
        return 'credits';
    }
    if ($isCourseQuestion && preg_match('/\b(passed|completed|finished)\b|نجحت|ناجح|اجتزت|اكملت|انهيت|خلصت/iu', $question)) {
        return 'completed';
    }
    return null;
}

function advisorPortalAnswer(string $answer, array $limitations = []): array
{
    return [
        'answer' => $answer,
        'sources' => [[
            'document_name' => 'Student Portal',
            'excerpt' => 'Your assigned study plan, final grades, enrollments, and published sections.',
        ]],
        'limitations' => $limitations,
    ];
}

function advisorStudentAnswer(PDO $pdo, int $studentId, string $intent, bool $arabic): array
{
    $student = $pdo->prepare('SELECT u.major_id, m.major_name FROM users u
        LEFT JOIN majors m ON m.id = u.major_id WHERE u.id = ? AND u.role = ?');
    $student->execute([$studentId, 'student']);
    $profile = $student->fetch(PDO::FETCH_ASSOC);
    $completed = $pdo->prepare('SELECT DISTINCT c.id, c.course_code, c.course_name, c.credit_hours
        FROM enrollments e JOIN grades g ON g.enrollment_id = e.id JOIN courses c ON c.id = e.course_id
        WHERE e.student_id = ? AND g.final_mark >= 60 ORDER BY c.course_code');
    $completed->execute([$studentId]);
    $passed = $completed->fetchAll(PDO::FETCH_ASSOC);
    $earned = array_sum(array_column($passed, 'credit_hours'));
    $passedIds = array_fill_keys(array_column($passed, 'id'), true);

    if ($intent === 'completed') {
        $heading = $arabic ? "المساقات المجتازة في سجلك ({$earned} ساعة):" : "Passed courses on your record ({$earned} credits):";
        if (!$passed) {
            return advisorPortalAnswer($arabic ? 'لا توجد مساقات مجتازة في سجلك حتى الآن.' : 'Your record has no passed courses yet.');
        }
        $lines = array_map(static function (array $course): string {
            return '• ' . $course['course_code'] . ' — ' . $course['course_name'];
        }, $passed);
        return advisorPortalAnswer($heading . "\n" . implode("\n", $lines));
    }

    $planQuery = $pdo->prepare('SELECT c.id, c.course_code, c.course_name, c.credit_hours,
        mc.study_year, mc.suggested_semester
        FROM major_courses mc JOIN courses c ON c.id = mc.course_id
        WHERE mc.major_id = ? ORDER BY mc.study_year, mc.suggested_semester, c.course_code');
    $planQuery->execute([$profile['major_id'] ?? null]);
    $plan = $planQuery->fetchAll(PDO::FETCH_ASSOC);
    $earnedText = $arabic ? "الساعات المجتازة في سجلك: {$earned}." : "Passed credits on your record: {$earned}.";
    if (!$plan) {
        $missing = $arabic ? 'لا توجد خطة دراسية مرتبطة بحسابك في البوابة.' : 'Your account has no study plan assigned in the portal.';
        return advisorPortalAnswer($earnedText . "\n" . $missing);
    }

    $remaining = array_values(array_filter($plan, static function (array $course) use ($passedIds): bool {
        return !isset($passedIds[$course['id']]);
    }));
    $remainingHours = array_sum(array_column($remaining, 'credit_hours'));
    if ($intent === 'credits') {
        $planHours = array_sum(array_column($plan, 'credit_hours'));
        $summary = $arabic
            ? "المتبقي في خطتك المسجلة ({$profile['major_name']}): {$remainingHours} من {$planHours} ساعة."
            : "Remaining in your assigned {$profile['major_name']} study plan: {$remainingHours} of {$planHours} credits.";
        return advisorPortalAnswer($earnedText . "\n" . $summary);
    }

    if (!$remaining) {
        return advisorPortalAnswer($earnedText . "\n" . ($arabic
            ? 'جميع مساقات خطتك المسجلة مجتازة.'
            : 'You have passed every course in your assigned study plan.'));
    }

    $active = activeAcademicSemester($pdo);
    $next = null;
    if ($active) {
        $nextQuery = $pdo->prepare('SELECT semester, academic_year FROM academic_semesters
            WHERE archived_at IS NULL AND start_date > ? ORDER BY start_date, id LIMIT 1');
        $nextQuery->execute([$active['start_date']]);
        $next = $nextQuery->fetch(PDO::FETCH_ASSOC);
    }

    $offered = [];
    $pending = [];
    if ($active) {
        $pendingQuery = $pdo->prepare('SELECT e.course_id FROM enrollments e
            JOIN course_sections s ON s.id = e.section_id LEFT JOIN grades g ON g.enrollment_id = e.id
            WHERE e.student_id = ? AND g.id IS NULL
            AND ((s.semester = ? AND s.academic_year = ?) OR (s.semester = ? AND s.academic_year = ?))');
        $pendingQuery->execute([$studentId, $active['semester'], $active['academic_year'],
            $next['semester'] ?? null, $next['academic_year'] ?? null]);
        $pending = array_fill_keys($pendingQuery->fetchAll(PDO::FETCH_COLUMN), true);
    }
    if ($next) {
        $offerings = $pdo->prepare('SELECT DISTINCT course_id FROM course_sections WHERE semester = ? AND academic_year = ?');
        $offerings->execute([$next['semester'], $next['academic_year']]);
        $offered = array_fill_keys($offerings->fetchAll(PDO::FETCH_COLUMN), true);
    }

    $candidates = array_values(array_filter($remaining, static function (array $course) use ($pending, $offered): bool {
        return !isset($pending[$course['id']]) && (!$offered || isset($offered[$course['id']]));
    }));
    $summary = $arabic
        ? "تخصصك في البوابة: {$profile['major_name']}.\n{$earnedText} المتبقي في الخطة: {$remainingHours} ساعة."
        : "Your portal major: {$profile['major_name']}.\n{$earnedText} Remaining study-plan credits: {$remainingHours}.";
    if (!$candidates) {
        $message = $arabic ? 'لا توجد مساقات إضافية يمكن اقتراحها من السجل الحالي وعروض الفصل المنشورة.'
            : 'No additional courses match your outstanding plan and the available offering information.';
        return advisorPortalAnswer($summary . "\n" . $message);
    }

    $heading = $offered
        ? ($arabic ? 'مساقات متبقية لها شعب منشورة للفصل القادم:' : 'Outstanding courses with published sections next semester:')
        : ($arabic ? 'عروض الفصل القادم غير منشورة في البوابة. هذه أولويات مقترحة حسب ترتيب خطتك:'
            : 'The portal has no published next-semester offerings yet. These are priorities from your study plan:');
    $lines = [];
    foreach (array_slice($candidates, 0, 5) as $course) {
        $hours = $arabic ? "{$course['credit_hours']} ساعة" : "{$course['credit_hours']} credits";
        $lines[] = "• {$course['course_code']} — {$course['course_name']} ({$hours})";
    }
    $limit = $arabic
        ? 'تحقق من المتطلبات السابقة والمواعيد والمقاعد في صفحة التسجيل قبل اختيار الشعب.'
        : 'Check prerequisites, meeting times, and available seats in Course Registration before selecting sections.';
    return advisorPortalAnswer($summary . "\n\n" . $heading . "\n" . implode("\n", $lines), [$limit]);
}
