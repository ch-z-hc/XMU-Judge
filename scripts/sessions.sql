-- 登录信息随 Symfony 会话一起过期、删除。公开的设备编号与会话凭据无关。
ALTER TABLE sessions
    ADD COLUMN IF NOT EXISTS xmu_account BINARY(32) NULL,
    ADD COLUMN IF NOT EXISTS xmu_device BINARY(16) NULL,
    ADD COLUMN IF NOT EXISTS xmu_browser BINARY(32) NULL,
    ADD COLUMN IF NOT EXISTS xmu_client VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS xmu_ip VARBINARY(16) NULL,
    ADD COLUMN IF NOT EXISTS xmu_login_at INT UNSIGNED NULL,
    ADD INDEX IF NOT EXISTS xmu_account_sessions (xmu_account, sess_lifetime);
