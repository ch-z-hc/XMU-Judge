CREATE TABLE IF NOT EXISTS xmu_problem_deleted (
    probid INT UNSIGNED NOT NULL PRIMARY KEY,
    deleted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    deleted_by INT UNSIGNED DEFAULT NULL,
    CONSTRAINT xmu_problem_deleted_fk FOREIGN KEY (probid) REFERENCES problem (probid) ON DELETE CASCADE,
    CONSTRAINT xmu_problem_deleted_user_fk FOREIGN KEY (deleted_by) REFERENCES `user` (userid) ON DELETE SET NULL
) ENGINE=InnoDB;
