-- 任务由发起者管理。线上题库仍然只使用原生 problem 和 xmu_problem_author。
CREATE TABLE IF NOT EXISTS xmu_qoj_job (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    userid INT UNSIGNED NOT NULL,
    source VARCHAR(32) NOT NULL,
    parentid BIGINT UNSIGNED NULL,
    payload MEDIUMTEXT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'queued',
    stage VARCHAR(64) NOT NULL DEFAULT '排队中',
    percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    detail VARCHAR(500) NOT NULL DEFAULT '',
    history TEXT NULL,
    title VARCHAR(120) NOT NULL DEFAULT '',
    attempt INT UNSIGNED NOT NULL DEFAULT 0,
    probid INT UNSIGNED NULL,
    digest CHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX owner_jobs(userid, id),
    INDEX queue(state, id),
    INDEX versions(userid, digest),
    CONSTRAINT xmu_qoj_owner FOREIGN KEY (userid) REFERENCES `user`(userid) ON DELETE CASCADE,
    CONSTRAINT xmu_qoj_result FOREIGN KEY (probid) REFERENCES problem(probid) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS xmu_qoj_worker (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    heartbeat DATETIME NOT NULL,
    status VARCHAR(120) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 旧任务保持原身份，网页解绑后不得自动使用其他账号。
ALTER TABLE xmu_qoj_job ADD COLUMN IF NOT EXISTS account_version CHAR(32) NULL;

-- 网页会话只保留随机版本和该版本下的身份摘要。浏览器资料位于实例私有的临时文件系统。
CREATE TABLE IF NOT EXISTS xmu_qoj_web (
    userid INT UNSIGNED NOT NULL PRIMARY KEY,
    version CHAR(32) NOT NULL,
    tag CHAR(64) NOT NULL,
    hint VARCHAR(12) NOT NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    CONSTRAINT xmu_qoj_web_owner FOREIGN KEY (userid) REFERENCES `user`(userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
