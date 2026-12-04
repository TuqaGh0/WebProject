<?php
function activeAcademicSemester(PDO $pdo, bool $lock = false): ?array
{
    $sql = 'SELECT id, semester, academic_year, start_date,
        registration_open = 1
        AND (registration_start IS NULL OR registration_start <= CURRENT_DATE())
        AND (registration_end IS NULL OR registration_end >= CURRENT_DATE()) AS can_register
        FROM academic_semesters WHERE active_slot = 1';
    return $pdo->query($sql . ($lock ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC) ?: null;
}
