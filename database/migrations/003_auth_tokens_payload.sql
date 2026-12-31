-- 이메일 변경 링크가 확인할 새 이메일 주소
ALTER TABLE auth_tokens ADD COLUMN payload VARCHAR(254) NULL DEFAULT NULL AFTER token_hash;
