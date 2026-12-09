-- Apply after admin-semesters.sql with application writes paused.
-- The existing XAMPP catalog uses signed INT identifiers.
CREATE TABLE IF NOT EXISTS course_offerings (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    semester_id INT NOT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_course_offering (course_id, semester_id),
    KEY offering_semester (semester_id),
    CONSTRAINT course_offerings_admin_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT course_offerings_course_fk FOREIGN KEY (course_id) REFERENCES courses(id),
    CONSTRAINT course_offerings_semester_fk FOREIGN KEY (semester_id) REFERENCES academic_semesters(id)
) ENGINE=InnoDB;

INSERT INTO course_offerings (semester_id, course_id)
SELECT DISTINCT a.id, s.course_id FROM course_sections s
JOIN academic_semesters a ON a.semester = s.semester AND a.academic_year = s.academic_year
LEFT JOIN course_offerings o ON o.semester_id = a.id AND o.course_id = s.course_id
WHERE o.id IS NULL;


-- Existing uniqueness constraints cover offering and section identities.
-- This index supports the term-first lookups shared by the portal pages.
SET @registration_index = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'course_sections'
      AND INDEX_NAME = 'registration_term_instructor'
), 'SELECT 1', 'ALTER TABLE course_sections ADD INDEX registration_term_instructor (academic_year, semester, doctor_id)');
PREPARE registration_index_stmt FROM @registration_index;
EXECUTE registration_index_stmt;
DEALLOCATE PREPARE registration_index_stmt;
