-- 글의 첨부 파일. 파일은 APP.UPLOAD_DIR에 stored_name으로 저장하고, 원래 이름은 내려받을 때만 씁니다.
CREATE TABLE IF NOT EXISTS attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    stored_name CHAR(32) NOT NULL,
    original_name VARCHAR(150) NOT NULL,
    mime VARCHAR(50) NOT NULL,
    size INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attachments_stored_name (stored_name),
    INDEX idx_attachments_post (post_id, id),
    CONSTRAINT fk_attachments_post
        FOREIGN KEY (post_id)
        REFERENCES posts (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
