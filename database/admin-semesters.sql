ALTER TABLE academic_semesters
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN registration_open TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN registration_start DATE NULL,
    ADD COLUMN registration_end DATE NULL,
    ADD COLUMN archived_at DATETIME NULL,
    ADD COLUMN active_slot TINYINT AS (CASE WHEN is_active = 1 THEN 1 ELSE NULL END) STORED,
    ADD UNIQUE KEY one_active_semester (active_slot);

UPDATE academic_semesters
SET is_active = 1, registration_open = 1
WHERE semester = 'First' AND academic_year = '2026/2027';
