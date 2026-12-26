-- 只存人工决定。没有记录时按姓名匹配，userid 为 NULL 表示该席位不关联。
CREATE TABLE IF NOT EXISTS xmu_season_award (
    event_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    team_name VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    member_name VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    userid INT UNSIGNED NULL,
    PRIMARY KEY (member_name, event_key, team_name),
    UNIQUE KEY xmu_award_once (userid, event_key),
    CONSTRAINT xmu_award_user_fk FOREIGN KEY (userid) REFERENCES `user` (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 保留旧版所有手工关联，只在首次升级时允许管理员排除误匹配。
SET @xmu_award_upgrade = IF(
    EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'xmu_season_award'
           AND column_name = 'userid' AND is_nullable = 'NO'
    ),
    'ALTER TABLE xmu_season_award MODIFY userid INT UNSIGNED NULL',
    'DO 0'
);
PREPARE xmu_upgrade FROM @xmu_award_upgrade;
EXECUTE xmu_upgrade;
DEALLOCATE PREPARE xmu_upgrade;
