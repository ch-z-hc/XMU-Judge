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

-- 老任务仍按匿名模式运行。账号换绑后不能用新身份继续旧任务。
ALTER TABLE xmu_qoj_job ADD COLUMN IF NOT EXISTS account_version CHAR(32) NULL;
ALTER TABLE xmu_qoj_worker ADD COLUMN IF NOT EXISTS public_key BINARY(32) NULL;

CREATE TABLE IF NOT EXISTS xmu_qoj_account (
    userid INT UNSIGNED NOT NULL PRIMARY KEY,
    version CHAR(32) NOT NULL,
    sealed BLOB NOT NULL,
    hint VARCHAR(12) NOT NULL,
    state VARCHAR(20) NOT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    checked_at DATETIME NULL,
    retry_at DATETIME NULL,
    INDEX pending(state, requested_at),
    CONSTRAINT xmu_qoj_account_owner FOREIGN KEY (userid) REFERENCES `user`(userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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
