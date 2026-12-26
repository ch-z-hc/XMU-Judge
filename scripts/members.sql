-- 学号仅本人及管理员可见，同一学号只属于一个个人账号。
CREATE TABLE IF NOT EXISTS xmu_person (
    userid INT UNSIGNED NOT NULL PRIMARY KEY,
    student_number VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
    grade SMALLINT UNSIGNED NULL,
    college VARCHAR(100) NOT NULL,
    full_name VARCHAR(64) NOT NULL,
    gender VARCHAR(8) NOT NULL,
    CONSTRAINT xmu_person_user_fk FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE,
    CONSTRAINT xmu_person_valid CHECK (CHAR_LENGTH(TRIM(student_number)) > 0
        AND CHAR_LENGTH(TRIM(college)) > 0 AND CHAR_LENGTH(TRIM(full_name)) > 0
        AND gender IN ('男', '女', '其他'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 旧资料保留空年级，用户下次保存资料时填写入学年份。
ALTER TABLE xmu_person ADD COLUMN IF NOT EXISTS grade SMALLINT UNSIGNED NULL AFTER student_number;

-- 1 为队长，2 和 3 为队员。历史成绩仍关联原始的个人或团队参赛身份。
CREATE TABLE IF NOT EXISTS xmu_roster (
    teamid INT UNSIGNED NOT NULL,
    seat TINYINT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    PRIMARY KEY (teamid, seat),
    UNIQUE KEY xmu_roster_member (userid, teamid),
    CONSTRAINT xmu_roster_seat CHECK (seat IN (1, 2, 3)),
    CONSTRAINT xmu_roster_team_fk FOREIGN KEY (teamid) REFERENCES team (teamid) ON DELETE CASCADE,
    CONSTRAINT xmu_roster_user_fk FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 旧版的 userid 单列唯一索引同时支撑外键。一次替换为联合索引，保留所有名单。
SET @xmu_roster_upgrade = IF(
    EXISTS (
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'xmu_roster'
          AND index_name = 'userid' AND non_unique = 0
        GROUP BY index_name HAVING COUNT(*) = 1 AND MAX(column_name) = 'userid'
    ),
    'ALTER TABLE xmu_roster ADD UNIQUE KEY xmu_roster_member (userid, teamid), DROP INDEX userid',
    'DO 0'
);
PREPARE xmu_upgrade FROM @xmu_roster_upgrade;
EXECUTE xmu_upgrade;
DEALLOCATE PREPARE xmu_upgrade;

-- 邀请与正式名单分开保存，由被邀请的个人账号确认。邀请编号用于识别已被撤回的旧邀请。
CREATE TABLE IF NOT EXISTS xmu_team_invite (
    inviteid INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    teamid INT UNSIGNED NOT NULL,
    captainid INT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    UNIQUE KEY xmu_invite_member (teamid, userid),
    CONSTRAINT xmu_invite_team_fk FOREIGN KEY (teamid) REFERENCES team (teamid) ON DELETE CASCADE,
    CONSTRAINT xmu_invite_captain_fk FOREIGN KEY (captainid) REFERENCES `user` (userid) ON DELETE CASCADE,
    CONSTRAINT xmu_invite_user_fk FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE,
    CONSTRAINT xmu_invite_not_self CHECK (userid <> captainid)
) ENGINE=InnoDB;
