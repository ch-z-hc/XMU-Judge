-- 每位作者每道题仅保留最近一份临时审查。采纳或放弃后清除，正式数据不存入本表。
CREATE TABLE IF NOT EXISTS xmu_problem_assist (
    probid INT UNSIGNED NOT NULL,
    userid INT UNSIGNED NOT NULL,
    request_id CHAR(32) CHARACTER SET ascii NOT NULL,
    version INT UNSIGNED NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    impact CHAR(64) CHARACTER SET ascii NOT NULL,
    draft MEDIUMTEXT NOT NULL,
    message VARCHAR(512) NOT NULL,
    review MEDIUMTEXT DEFAULT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (probid, userid),
    INDEX assist_queue (state, updated_at),
    INDEX assist_owner (userid, state),
    CONSTRAINT assist_problem_fk FOREIGN KEY (probid) REFERENCES problem (probid) ON DELETE CASCADE,
    CONSTRAINT assist_user_fk FOREIGN KEY (userid) REFERENCES user (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 每位用户的 AI 验题接口配置。密钥使用应用密钥加密后存储，不返回明文。
CREATE TABLE IF NOT EXISTS xmu_assist_config (
    userid INT UNSIGNED NOT NULL,
    provider VARCHAR(32) CHARACTER SET ascii NOT NULL,
    protocol VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '',
    base_url VARCHAR(256) NOT NULL DEFAULT '',
    model VARCHAR(128) NOT NULL DEFAULT '',
    api_key_enc MEDIUMTEXT DEFAULT NULL,
    key_hint VARCHAR(32) NOT NULL DEFAULT '',
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (userid),
    CONSTRAINT assist_config_user_fk FOREIGN KEY (userid) REFERENCES user (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
