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
