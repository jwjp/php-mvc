-- role: member(일반 회원), admin(다른 회원의 글과 댓글도 삭제). deleted_at: 탈퇴한 시각.
ALTER TABLE users
    ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'member' AFTER session_version,
    ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL;
