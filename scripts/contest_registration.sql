-- 比赛报名关系表：记录在赛前或赛中已报名参加某场比赛的个人/队伍。
CREATE TABLE IF NOT EXISTS xmu_contest_registration (
    cid INT UNSIGNED NOT NULL,
    teamid INT UNSIGNED NOT NULL,
    registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (cid, teamid),
    KEY idx_xmu_contest_reg_team (teamid),
    CONSTRAINT fk_xmu_contest_reg_contest FOREIGN KEY (cid) REFERENCES contest (cid) ON DELETE CASCADE,
    CONSTRAINT fk_xmu_contest_reg_team FOREIGN KEY (teamid) REFERENCES team (teamid) ON DELETE CASCADE
) ENGINE=InnoDB;
