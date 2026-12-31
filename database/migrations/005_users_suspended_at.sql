-- 관리자가 글쓰기를 막은 시각. 정지된 회원도 로그인하고 자기 글을 지우거나 탈퇴할 수 있습니다.
ALTER TABLE users ADD COLUMN suspended_at DATETIME NULL DEFAULT NULL;
