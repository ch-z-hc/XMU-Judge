-- 校内比赛赛制（icpc / ccpc）；未记录时默认为 icpc。
CREATE TABLE IF NOT EXISTS xmu_contest_format (
    cid INT UNSIGNED NOT NULL PRIMARY KEY,
    format VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'icpc',
    CONSTRAINT fk_xmu_contest_format_contest FOREIGN KEY (cid) REFERENCES contest (cid) ON DELETE CASCADE,
    CHECK (format IN ('icpc', 'ccpc'))
) ENGINE=InnoDB;

-- 区域赛（SRK）5 小时实时计时记录：每个账号对同一场区域赛最多记录一次实时计时。
CREATE TABLE IF NOT EXISTS xmu_srk_vp (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) CHARACTER SET ascii NOT NULL,
    userid INT UNSIGNED NOT NULL,
    format VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'icpc',
    starttime DECIMAL(32,9) UNSIGNED NOT NULL,
    endtime DECIMAL(32,9) UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_xmu_srk_vp_slug_user (slug, userid),
    KEY idx_xmu_srk_vp_user (userid),
    CONSTRAINT fk_xmu_srk_vp_user FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE,
    CHECK (format IN ('icpc', 'ccpc'))
) ENGINE=InnoDB;
