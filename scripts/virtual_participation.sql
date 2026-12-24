-- 虚拟参赛记录表：每个个人 / 队伍对同一场已结束比赛最多进行一次虚拟参赛。
CREATE TABLE IF NOT EXISTS xmu_virtual_participation (
    vpid INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    cid INT UNSIGNED NOT NULL,
    teamid INT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    starttime DECIMAL(32,9) UNSIGNED NOT NULL,
    endtime DECIMAL(32,9) UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_xmu_vp_contest_team (cid, teamid),
    KEY idx_xmu_vp_team (teamid),
    KEY idx_xmu_vp_contest_start (cid, starttime),
    CONSTRAINT fk_xmu_vp_contest FOREIGN KEY (cid) REFERENCES contest (cid) ON DELETE CASCADE,
    CONSTRAINT fk_xmu_vp_team FOREIGN KEY (teamid) REFERENCES team (teamid) ON DELETE CASCADE,
    CONSTRAINT fk_xmu_vp_user FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 虚拟参赛提交映射表：将提交与虚拟场次关联，并记录相对于虚拟开赛时间的偏移秒数。
CREATE TABLE IF NOT EXISTS xmu_virtual_submission (
    submitid INT UNSIGNED NOT NULL PRIMARY KEY,
    vpid INT UNSIGNED NOT NULL,
    cid INT UNSIGNED NOT NULL,
    teamid INT UNSIGNED NOT NULL,
    rel_time DECIMAL(32,9) NOT NULL,
    KEY idx_xmu_vs_vp (vpid),
    KEY idx_xmu_vs_contest_rel (cid, rel_time),
    CONSTRAINT fk_xmu_vs_submission FOREIGN KEY (submitid) REFERENCES submission (submitid) ON DELETE CASCADE,
    CONSTRAINT fk_xmu_vs_vp FOREIGN KEY (vpid) REFERENCES xmu_virtual_participation (vpid) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 外站个人赛按相对时间和判定回放，不创建可登录的队伍或待评测任务。
CREATE TABLE IF NOT EXISTS xmu_history_player (
    cid INT UNSIGNED NOT NULL,
    slot INT UNSIGNED NOT NULL,
    student_number VARCHAR(32) CHARACTER SET ascii NOT NULL,
    display_order INT UNSIGNED NOT NULL,
    PRIMARY KEY (cid, slot),
    UNIQUE KEY history_number (cid, student_number),
    UNIQUE KEY history_order (cid, display_order),
    CONSTRAINT history_contest FOREIGN KEY (cid) REFERENCES contest (cid) ON DELETE CASCADE,
    CHECK (slot > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS xmu_history_submission (
    cid INT UNSIGNED NOT NULL,
    source_id INT UNSIGNED NOT NULL,
    slot INT UNSIGNED NOT NULL,
    probid INT UNSIGNED NOT NULL,
    rel_time INT UNSIGNED NOT NULL,
    result VARCHAR(32) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (cid, source_id),
    KEY history_time (cid, rel_time, source_id),
    CONSTRAINT history_participant FOREIGN KEY (cid, slot) REFERENCES xmu_history_player (cid, slot) ON DELETE CASCADE,
    CONSTRAINT history_problem FOREIGN KEY (cid, probid) REFERENCES contestproblem (cid, probid) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 源码只在赛后按提交读取，不参与榜单回放或评测。
CREATE TABLE IF NOT EXISTS xmu_history_detail (
    cid INT UNSIGNED NOT NULL,
    source_id INT UNSIGNED NOT NULL,
    language VARCHAR(64) NOT NULL,
    sourcecode MEDIUMBLOB NOT NULL,
    score TINYINT UNSIGNED NOT NULL,
    time_ms INT UNSIGNED DEFAULT NULL,
    memory_kib INT UNSIGNED DEFAULT NULL,
    diagnostics MEDIUMTEXT DEFAULT NULL,
    tests JSON NOT NULL,
    PRIMARY KEY (cid, source_id),
    CONSTRAINT history_detail_submission FOREIGN KEY (cid, source_id)
        REFERENCES xmu_history_submission (cid, source_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
