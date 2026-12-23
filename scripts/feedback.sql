-- 站点反馈独立于比赛和答疑，图片只能随所属对话读取。
CREATE TABLE IF NOT EXISTS xmu_feedback (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_id INT UNSIGNED NOT NULL,
    subject VARCHAR(100) NOT NULL,
    last_message INT UNSIGNED NOT NULL DEFAULT 0,
    pending TINYINT(1) NOT NULL DEFAULT 1,
    unread TINYINT(1) NOT NULL DEFAULT 0,
    INDEX feedback_owner (owner_id, last_message),
    INDEX feedback_queue (pending, last_message),
    CONSTRAINT feedback_user FOREIGN KEY (owner_id) REFERENCES `user` (userid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS xmu_feedback_message (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    thread_id INT UNSIGNED NOT NULL,
    sender_id INT UNSIGNED NOT NULL,
    staff TINYINT(1) NOT NULL,
    body TEXT NOT NULL,
    created_at INT UNSIGNED NOT NULL,
    image_count TINYINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    UNIQUE KEY feedback_request (sender_id, request_key),
    INDEX feedback_timeline (thread_id, id),
    INDEX feedback_rate (sender_id, created_at),
    CONSTRAINT feedback_thread FOREIGN KEY (thread_id) REFERENCES xmu_feedback (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS xmu_feedback_image (
    message_id INT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    content MEDIUMBLOB NOT NULL,
    PRIMARY KEY (message_id, position),
    CONSTRAINT feedback_message FOREIGN KEY (message_id) REFERENCES xmu_feedback_message (id) ON DELETE CASCADE
) ENGINE=InnoDB;
