<?php
function academicRegistrationCondition(): string
{
    return 'is_active = 1 AND registration_open = 1 AND archived_at IS NULL
        AND (end_date IS NULL OR end_date >= CURRENT_DATE())
        AND (registration_start IS NULL OR registration_start <= CURRENT_DATE())
        AND (registration_end IS NULL OR registration_end >= CURRENT_DATE())';
}

function activeAcademicSemester(PDO $pdo, bool $lock = false): ?array
{
    $sql = 'SELECT id, semester, academic_year, start_date, ' . academicRegistrationCondition() . ' AS can_register
        FROM academic_semesters WHERE active_slot = 1';
    return $pdo->query($sql . ($lock ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC) ?: null;
}
