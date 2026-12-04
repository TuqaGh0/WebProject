ALTER TABLE majors
    ADD COLUMN department_id INT NULL,
    ADD CONSTRAINT majors_department_fk FOREIGN KEY (department_id) REFERENCES departments(id);
