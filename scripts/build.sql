-- 草稿、验题输出和备选题包仅作者本人可取。明确应用后才更新原生测试点。
CREATE TABLE IF NOT EXISTS xmu_problem_build (
    probid INT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    draft MEDIUMTEXT NOT NULL,
    message TEXT NOT NULL,
    report MEDIUMTEXT DEFAULT NULL,
    package LONGBLOB DEFAULT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (probid, userid),
    INDEX build_queue (state, updated_at),
    INDEX build_owner (userid, state),
    CONSTRAINT xmu_build_problem_fk FOREIGN KEY (probid) REFERENCES problem (probid) ON DELETE CASCADE,
    CONSTRAINT xmu_build_user_fk FOREIGN KEY (userid) REFERENCES user (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @xmu_build_upgrade = IF(
    EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'xmu_problem_build'
           AND column_name = 'package' AND data_type = 'mediumblob'
    ),
    'ALTER TABLE xmu_problem_build MODIFY package LONGBLOB DEFAULT NULL',
    'DO 0'
);
PREPARE xmu_upgrade FROM @xmu_build_upgrade;
EXECUTE xmu_upgrade;
DEALLOCATE PREPARE xmu_upgrade;
