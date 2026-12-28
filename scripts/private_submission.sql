-- 私有题的个人提交由本地隔离队列处理，不进入比赛、正式提交或验题草稿。
CREATE TABLE IF NOT EXISTS xmu_private_submission (
    submitid INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    probid INT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    langid VARCHAR(32) NOT NULL,
    sourcecode MEDIUMTEXT NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    result VARCHAR(32) CHARACTER SET ascii DEFAULT NULL,
    message TEXT NOT NULL,
    report MEDIUMTEXT DEFAULT NULL,
    submittime DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX private_queue (state, submitid),
    INDEX private_owner (userid, probid, submitid),
    CONSTRAINT xmu_private_problem_fk FOREIGN KEY (probid) REFERENCES problem (probid) ON DELETE CASCADE,
    CONSTRAINT xmu_private_user_fk FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
