<?php

declare(strict_types=1);

// board.php와 community.php가 함께 쓰는 게시판 테스트 도구입니다. MAIL.TRANSPORT = log 설정이 필요합니다.

require __DIR__ . '/http.php';

$createdUserIds = [];

/** 브라우저처럼 HTML을 요청합니다. 본문은 form 형식으로 보냅니다. */
function page(string $method, string $path, ?array $form = null): array
{
    global $baseUrl;
    return request($baseUrl, $method, $path, $form, $form === null ? null : 'application/x-www-form-urlencoded', true, ['Accept: text/html']);
}

/** 새 세션을 열고 CSRF 토큰을 받습니다. 다른 회원으로 바꿀 때 사용합니다. */
function freshSession(): void
{
    global $baseUrl, $requestCookie, $csrfToken;
    $requestCookie = $csrfToken = '';
    refreshToken();
}

/** 로그인·로그아웃으로 세션이 바뀐 뒤 새 CSRF 토큰을 받습니다. */
function refreshToken(): void
{
    global $baseUrl, $csrfToken;
    $csrfToken = request($baseUrl, 'GET', '/csrf-token')['body']['token'] ?? '';
    verify(strlen($csrfToken) === 64, 'A CSRF token must be issued.');
}

/** 메일 로그 파일 경로입니다. 이 테스트는 MAIL.TRANSPORT = log 설정이 필요합니다. */
function mailLogPath(): string
{
    global $config, $root;
    verify(($config['MAIL']['TRANSPORT'] ?? 'log') === 'log', 'Board tests require MAIL.TRANSPORT = log.');
    $path = $config['MAIL']['LOG_PATH'] ?? 'mail.log';
    return preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) ? $path : $root . '/' . $path;
}

/** 받는 사람에게 마지막으로 보낸 메일에서 링크 경로(/...?token=...)를 꺼냅니다. */
function lastMailLink(string $to, string $path): ?string
{
    $log = is_file(mailLogPath()) ? (string) file_get_contents(mailLogPath()) : '';
    $found = null;
    foreach (explode("\n=== ", "\n" . $log) as $message) {
        if (str_contains($message, "\nTo: {$to}\n")
            && preg_match('#https?://[^/\s]+(' . preg_quote($path, '#') . '\?token=[a-f0-9]{64})#', $message, $match)) {
            $found = $match[1];
        }
    }
    return $found;
}

/** 메일 링크를 열고 확인 버튼을 누른 것처럼 POST합니다. */
function confirmLink(string $link): array
{
    [$path, $query] = explode('?token=', $link);
    return page('POST', $path, ['token' => $query]);
}

function mailCount(string $to): int
{
    $log = is_file(mailLogPath()) ? (string) file_get_contents(mailLogPath()) : '';
    return substr_count($log, "\nTo: {$to}\n");
}

function signup(string $loginId, string $password): int
{
    global $pdo, $createdUserIds, $requestCookie;
    $before = $requestCookie;
    $response = page('POST', '/signup', [
        'loginId' => $loginId, 'displayName' => 'Tester ' . $loginId, 'email' => $loginId . '@example.test',
        'password' => $password, 'passwordConfirm' => $password,
    ]);
    verify($response['status'] === 303 && ($response['headers']['location'] ?? '') === '/', 'Signup must redirect to the list.');
    verify($requestCookie !== $before, 'Signup must issue a new session ID.');
    $statement = $pdo->prepare('SELECT id FROM users WHERE login_id = ?');
    $statement->execute([$loginId]);
    $id = (int) $statement->fetchColumn();
    verify($id > 0, 'Signup must create the user.');
    $createdUserIds[] = $id;
    refreshToken();
    return $id;
}

function createdId(array $response, string $pattern): int
{
    verify($response['status'] === 303, 'Expected a 303 redirect, got ' . $response['status'] . '.');
    verify(preg_match($pattern, $response['headers']['location'] ?? '', $match) === 1, 'Unexpected redirect target.');
    return (int) $match[1];
}

/** 이 테스트가 만든 회원, 글, 댓글, 첨부 파일, 시도 기록을 지웁니다. */
function cleanUpBoard(PDO $pdo, string $startedAt, array $loginIds): void
{
    global $config, $createdUserIds;
    // 이 테스트가 남긴 시도 기록만 지웁니다. 같은 IP의 이전 기록은 그대로 둡니다.
    // RateLimiter와 같은 방식(버킷 . "\0" . 키)으로 해시를 만듭니다.
    $hashes = array_map(static fn (string $bucket): string => hash('sha256', $bucket . "\0" . '127.0.0.1'), ['login-ip', 'reset-ip', 'signup-ip']);
    foreach ($loginIds as $loginId) {
        $hashes[] = hash('sha256', "login-id\0" . $loginId);
    }
    foreach ($createdUserIds as $id) {
        foreach (['post-user', 'file-user', 'comment-user', 'report-user'] as $bucket) {
            $hashes[] = hash('sha256', $bucket . "\0" . $id);
        }
    }
    $placeholders = implode(',', array_fill(0, count($hashes), '?'));
    $pdo->prepare("DELETE FROM rate_limits WHERE created_at >= ? AND key_hash IN ({$placeholders})")
        ->execute([$startedAt, ...$hashes]);
    if ($createdUserIds === []) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($createdUserIds), '?'));
    $files = $pdo->prepare("SELECT a.stored_name FROM attachments a JOIN posts p ON p.id = a.post_id WHERE p.user_id IN ({$placeholders})");
    $files->execute($createdUserIds);
    $storage = new Model\Board\AttachmentStorage($config);
    foreach ($files->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $storage->delete($name);
    }
    $pdo->prepare("DELETE a FROM attachments a JOIN posts p ON p.id = a.post_id WHERE p.user_id IN ({$placeholders})")->execute($createdUserIds);
    $pdo->prepare("DELETE c FROM comments c JOIN posts p ON p.id = c.post_id WHERE p.user_id IN ({$placeholders})")->execute($createdUserIds);
    $pdo->prepare("DELETE FROM comments WHERE user_id IN ({$placeholders})")->execute($createdUserIds);
    $pdo->prepare("DELETE FROM posts WHERE user_id IN ({$placeholders})")->execute($createdUserIds);
    $pdo->prepare("DELETE FROM users WHERE id IN ({$placeholders})")->execute($createdUserIds);
}
