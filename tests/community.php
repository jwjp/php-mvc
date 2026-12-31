<?php

declare(strict_types=1);

// 게시판의 검색, 첨부 파일, 관리자, 이메일 변경, 탈퇴를 실제 서버와 MySQL로 확인합니다.

use Model\Board\AttachmentStorage;
use Model\Board\UserModel;

require __DIR__ . '/support/board.php';

$temporaryFiles = [];

/** 내용이 정해진 업로드용 파일을 만듭니다. */
function upload(string $content, string $name): CURLFile
{
    global $temporaryFiles;
    $temporaryFiles[] = $path = tempnam(sys_get_temp_dir(), 'php-mvc-upload-');
    file_put_contents($path, $content);
    return new CURLFile($path, 'application/octet-stream', $name);
}

/** @param array<string, mixed> $form 파일은 'files[0]' => CURLFile로 넣습니다. */
function multipart(string $path, array $form): array
{
    global $baseUrl;
    return request($baseUrl, 'POST', $path, $form, 'multipart/form-data', true, ['Accept: text/html']);
}

/** 가입하고 메일 인증까지 마칩니다. */
function verifiedUser(string $loginId, string $password): int
{
    freshSession();
    $id = signup($loginId, $password);
    verify(confirmLink((string) lastMailLink($loginId . '@example.test', '/verify-email'))['status'] === 303, 'Verification must succeed.');
    return $id;
}

function login(string $loginId, string $password): int
{
    freshSession();
    $status = page('POST', '/login', ['loginId' => $loginId, 'password' => $password])['status'];
    refreshToken();
    return $status;
}

function storedNames(PDO $pdo, int $postId): array
{
    $statement = $pdo->prepare('SELECT id, stored_name FROM attachments WHERE post_id = ? ORDER BY id');
    $statement->execute([$postId]);
    return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}

try {
    startServer();
    $pdo = connectDatabase();
    $startedAt = (string) $pdo->query('SELECT NOW() - INTERVAL 1 SECOND')->fetchColumn();
    $suffix = bin2hex(random_bytes(4));
    $password = 'pw-' . bin2hex(random_bytes(8));
    $storage = new AttachmentStorage($config);
    $author = 'author_' . $suffix;
    $admin = 'admin_' . $suffix;
    $authorId = verifiedUser($author, $password);

    // 검색
    $first = createdId(page('POST', '/posts', ['title' => "사과 {$suffix}", 'body' => '빨간 과일 100% 주스']), '#^/posts/(\d+)$#');
    $second = createdId(page('POST', '/posts', ['title' => "바나나 {$suffix}", 'body' => '노란 과일']), '#^/posts/(\d+)$#');
    $search = static function (string $query): array {
        $response = page('GET', '/?' . http_build_query(['q' => $query]));
        verify($response['status'] === 200, "Searching for {$query} must succeed.");
        preg_match_all('#class="post-title" href="/posts/(\d+)"#', $response['raw'], $matches);
        return array_map('intval', $matches[1]);
    };
    verify($search($suffix) === [$second, $first], 'Search must match titles, newest first.');
    verify($search("{$suffix} 빨간") === [$first], 'Every word must match the title or the body.');
    verify($search("{$suffix} 100%") === [$first] && $search("{$suffix} 노%과") === [] && $search("{$suffix} 노_ 과일") === [], 'LIKE wildcards must be literal.');
    verify($search("{$suffix} \\") === [] && $search("' OR 1=1 -- {$suffix}") === [], 'Special characters must be harmless.');
    verify(str_contains(page('GET', '/?q=' . rawurlencode('"><script>'))['raw'], 'value="&quot;&gt;&lt;script&gt;"'), 'The search box must escape the query.');
    verify(page('GET', '/?q[]=x')['status'] === 200 && page('GET', '/?q=%ff')['status'] === 200, 'Malformed queries must not fail.');
    $insert = $pdo->prepare('INSERT INTO posts (user_id, title, body) VALUES (?, ?, ?)');
    for ($i = 0; $i < 9; $i++) {
        $insert->execute([$authorId, "{$suffix} 채우기", 'x']);
    }
    $response = page('GET', '/?q=' . $suffix);
    verify(str_contains($response['raw'], 'href="/?q=' . $suffix . '&amp;page=2" rel="next"'), 'Paging must keep the query.');
    pass('search matches every word, treats wildcards literally and keeps the query while paging');

    // 첨부 파일
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    // 촬영 정보가 든 이미지. 저장할 때 지워져 $png와 같아져야 합니다.
    $text = 'tEXt' . "Comment\0GPS 37.5";
    $pngWithText = substr($png, 0, 33) . pack('N', strlen($text) - 4) . $text . pack('N', crc32($text)) . substr($png, 33);
    $html = '<script>alert(1)</script>';
    foreach ([
        'virus.php' => ['<?php echo 1;', '첨부할 수 없는 형식'],
        'page.html' => [$html, '첨부할 수 없는 형식'],
        'image.svg' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', '첨부할 수 없는 형식'],
        'fake.png' => [$html, '내용이 확장자와 다릅니다'],
        'empty.txt' => ['', '빈 파일'],
        'broken.png' => [substr($png, 0, 40), '손상된 이미지'],
        'big.txt' => [str_repeat('x', 1024 * 1024 + 1), '너무 큽니다'],
    ] as $name => [$content, $message]) {
        $response = multipart('/posts', ['title' => "거부 {$suffix}", 'body' => '남아야 하는 본문', 'files[0]' => upload($content, $name)]);
        verify($response['status'] === 422 && str_contains($response['raw'], $message), "{$name} must be rejected.");
        verify(str_contains($response['raw'], '남아야 하는 본문</textarea>'), 'Rejected uploads must keep the entered text.');
    }
    $six = [];
    for ($i = 0; $i < 6; $i++) { $six["files[{$i}]"] = upload('x', "{$i}.txt"); }
    verify(multipart('/posts', ['title' => "거부 {$suffix}", 'body' => 'x'] + $six)['status'] === 422, 'Too many files must be rejected.');
    verify(multipart('/posts', ['title' => 'x', 'body' => 'x', 'files[0]' => upload(str_repeat('x', 3 * 1024 * 1024 + 1), 'x.txt')])['status'] === 413, 'Bodies over post_max_size must return 413.');
    verify($search("거부 {$suffix}") === [], 'Rejected uploads must not create posts.');

    $postId = createdId(multipart('/posts', [
        'title' => "첨부 {$suffix}", 'body' => 'x', 'files[0]' => upload($pngWithText, '그림.png'), 'files[1]' => upload($html, '../../문서 1.txt'),
    ]), '#^/posts/(\d+)$#');
    $names = storedNames($pdo, $postId);
    [$imageId, $textId] = array_keys($names);
    foreach ($names as $name) {
        verify(is_file($storage->path($name)), 'Uploaded files must be stored.');
    }
    $response = page('GET', '/posts/' . $postId);
    verify(str_contains($response['raw'], '<img src="/attachments/' . $imageId . '" alt="그림.png"') && !str_contains($response['raw'], '<img src="/attachments/' . $textId), 'Only images must be shown inline.');
    freshSession();
    $response = page('GET', '/attachments/' . $imageId);
    verify($response['raw'] === $png && $response['contentType'] === 'image/png' && str_starts_with($response['headers']['content-disposition'], 'inline;'), 'Images must be served without metadata.');
    $response = page('GET', '/attachments/' . $textId);
    verify($response['raw'] === $html && $response['contentType'] === 'application/octet-stream', 'Other files must not be opened as HTML.');
    verify(str_starts_with($response['headers']['content-disposition'], 'attachment;') && str_ends_with($response['headers']['content-disposition'], "filename*=UTF-8''" . rawurlencode('문서 1.txt')), 'Downloads must use the cleaned original name.');
    verify(str_contains($response['headers']['content-security-policy'], 'sandbox') && $response['headers']['x-content-type-options'] === 'nosniff', 'Downloads must be sandboxed.');
    $response = page('HEAD', '/attachments/' . $imageId);
    verify($response['status'] === 200 && $response['raw'] === '' && $response['headers']['content-length'] === (string) strlen($png), 'HEAD must only describe the file.');
    verify(page('GET', '/attachments/999999999')['status'] === 404, 'Missing files must return 404.');
    pass('attachments are checked, stored outside the web root and served safely');

    // 첨부 파일 수정. 다른 글의 파일은 뺄 수 없습니다.
    verify(login($author, $password) === 303, 'The author must log in.');
    $otherPost = createdId(multipart('/posts', ['title' => "다른 글 {$suffix}", 'body' => 'x', 'files[0]' => upload('keep', 'keep.txt')]), '#^/posts/(\d+)$#');
    $otherFile = array_key_first(storedNames($pdo, $otherPost));
    $response = multipart('/posts/' . $postId, [
        '_method' => 'PUT', 'title' => "첨부 {$suffix}", 'body' => 'y', 'removeFiles[0]' => (string) $textId, 'removeFiles[1]' => (string) $otherFile,
        'files[0]' => upload('new', 'new.txt'),
    ]);
    verify($response['status'] === 303, 'Editing attachments must succeed.');
    $after = storedNames($pdo, $postId);
    verify(count($after) === 2 && isset($after[$imageId]) && !isset($after[$textId]), 'The selected file must be replaced.');
    clearstatcache(); // 파일은 서버 프로세스가 지우므로 이 프로세스의 확인 결과를 비웁니다.
    verify(!is_file($storage->path($names[$textId])), 'Removed files must be deleted from disk.');
    verify(count(storedNames($pdo, $otherPost)) === 1, 'Files of another post must not be removed.');
    page('POST', '/posts/' . $postId, ['_method' => 'DELETE']);
    verify(page('GET', '/attachments/' . $imageId)['status'] === 404, 'Files of deleted posts must not be served.');
    $pdo->prepare('UPDATE posts SET deleted_at = NOW() - INTERVAL 31 DAY WHERE id = ?')->execute([$postId]);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console.php') . ' prune 2>&1', $output, $code);
    verify($code === 0 && !is_file($storage->path($names[$imageId])) && storedNames($pdo, $postId) === [], 'prune must delete files of old deleted posts: ' . implode("\n", $output));
    verify(is_file($storage->path(storedNames($pdo, $otherPost)[$otherFile])), 'prune must keep files of live posts.');
    $left = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE id = ?');
    $left->execute([$postId]);
    verify((int) $left->fetchColumn() === 0, 'prune must erase old deleted posts.');
    pass('attachments can be replaced, stop being served with the post and are pruned later');

    // 관리자
    verifiedUser($admin, $password);
    $deleteOther = static fn (): array => page('POST', '/posts/' . $otherPost, ['_method' => 'DELETE']);
    verify($deleteOther()['status'] === 403, 'Members must not delete posts of others.');
    verify((new UserModel($config))->setRole($admin, 'admin') && !(new UserModel($config))->setRole('none_' . $suffix, 'admin'), 'Roles must change only for existing members.');
    $response = page('GET', '/posts/' . $otherPost);
    verify(str_contains($response['raw'], 'value="DELETE"') && !str_contains($response['raw'], '/edit"'), 'Admins must see delete but not edit.');
    verify(page('GET', '/posts/' . $otherPost . '/edit')['status'] === 403, 'Admins must not edit posts of others.');
    verify($deleteOther()['status'] === 303, 'Admins must be able to delete posts of others.');
    pass('admins can delete but not edit posts of others');

    // 신고
    $adminLogin = [$requestCookie, $csrfToken];
    $comment = createdId(page('POST', "/posts/{$first}/comments", ['body' => '문제 댓글']), '#comment-(\d+)$#');
    verify(page('POST', "/posts/{$first}/report", ['comment' => $comment, 'reason' => 'x'])['status'] === 409, 'Members must not report themselves.');
    verify(login($author, $password) === 303, 'The author must log in.');
    verify(page('GET', '/admin/reports')['status'] === 403, 'Only admins may see reports.');
    verify(page('GET', "/posts/{$first}/report")['status'] === 409, 'Authors must not report their own posts.');
    verify(page('GET', "/posts/{$second}/report?comment={$comment}")['status'] === 404, 'The comment must belong to the post.');
    verify(str_contains(page('GET', "/posts/{$first}/report?comment={$comment}")['raw'], '문제 댓글'), 'The form must show what is reported.');
    verify(page('POST', "/posts/{$first}/report", ['comment' => $comment, 'reason' => ' '])['status'] === 422, 'A reason must be required.');
    foreach (['신고했습니다', '이미 신고'] as $message) {
        verify(page('POST', "/posts/{$first}/report", ['comment' => $comment, 'reason' => "<b>광고 {$suffix}</b>"])['status'] === 303, 'Reports must be accepted.');
        verify(str_contains(page('GET', "/posts/{$first}")['raw'], $message), 'Reports must be counted once.');
    }
    $reportId = static function () use ($pdo, $comment): int {
        $statement = $pdo->prepare('SELECT id FROM reports WHERE comment_id = ?');
        $statement->execute([$comment]);
        return (int) $statement->fetchColumn();
    };
    $id = $reportId();
    [$requestCookie, $csrfToken] = $adminLogin;
    $listed = static fn (): bool => str_contains(page('GET', '/admin/reports')['raw'], "/admin/reports/{$id}\"");
    verify($listed() && str_contains(page('GET', '/admin/reports')['raw'], "&lt;b&gt;광고 {$suffix}&lt;/b&gt;"), 'Admins must see the escaped report.');
    verify(str_contains(page('GET', '/')['raw'], 'href="/admin/reports">신고 '), 'Admins must be told about open reports.');
    verify(page('POST', "/admin/reports/{$id}", ['_method' => 'PUT'])['status'] === 303 && !$listed(), 'Resolved reports must leave the list.');
    $pdo->prepare('UPDATE reports SET resolved_at = NULL WHERE id = ?')->execute([$id]);
    verify($listed() && page('POST', "/comments/{$comment}", ['_method' => 'DELETE'])['status'] === 303 && !$listed(), 'Reports of deleted comments must leave the list.');
    $pdo->prepare('UPDATE comments SET deleted_at = NOW() - INTERVAL 31 DAY WHERE id = ?')->execute([$comment]);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console.php') . ' prune 2>&1', $output, $code);
    verify($code === 0 && $reportId() === 0, 'prune must erase old deleted comments and their reports.');
    pass('members can report posts and comments, and admins can resolve the reports');

    // 정지
    $adminSession = [$requestCookie, $csrfToken];
    $response = page('GET', '/admin/members?q=' . $author);
    verify($response['status'] === 200 && str_contains($response['raw'], "/admin/members/{$authorId}/suspension"), 'Admins must find members.');
    $setSuspended = static fn (int $id, string $method): int => page('POST', "/admin/members/{$id}/suspension", ['_method' => $method])['status'];
    verify($setSuspended($authorId, 'PUT') === 303 && str_contains(page('GET', '/admin/members')['raw'], '정지됨'), 'Admins must suspend members.');
    verify($setSuspended(end($createdUserIds), 'PUT') === 409 && $setSuspended(999999999, 'PUT') === 404, 'Admins and missing members must not be suspended.');
    verify(login($author, $password) === 303, 'Suspended members must still log in.');
    verify(page('GET', '/admin/members')['status'] === 403 && $setSuspended($authorId, 'DELETE') === 403, 'Members must not manage members.');
    foreach (['/posts' => [], "/posts/{$first}" => ['_method' => 'PUT'], "/posts/{$first}/comments" => []] as $path => $extra) {
        $response = page('POST', $path, ['title' => 'x', 'body' => 'x'] + $extra);
        verify($response['status'] === 403 && str_contains($response['raw'], '정지한 계정'), "Suspended members must not write to {$path}.");
    }
    $authorSession = [$requestCookie, $csrfToken];
    [$requestCookie, $csrfToken] = $adminSession;
    verify($setSuspended($authorId, 'DELETE') === 303, 'Admins must lift suspensions.');
    [$requestCookie, $csrfToken] = $authorSession;
    verify(page('GET', '/posts/new')['status'] === 200, 'Members must write again after the suspension.');
    pass('admins can suspend members, who can then only read and delete');

    // 도배 방지. 앞에서 쓴 횟수를 지우고 셉니다.
    $limiter = new Model\Board\RateLimiter($config);
    foreach (['post-user', 'file-user', 'comment-user'] as $bucket) {
        $limiter->clear($bucket, (string) $authorId);
    }
    for ($i = 0; $i < 20; $i++) {
        verify(page('POST', "/posts/{$first}/comments", ['body' => "{$i}"])['status'] === 303, 'Comments within the limit must be accepted.');
    }
    $response = page('POST', "/posts/{$first}/comments", ['body' => '막힌 댓글']);
    verify($response['status'] === 429 && str_contains($response['raw'], '>막힌 댓글</textarea>'), 'Too many comments must be blocked without losing the text.');
    for ($i = 0; $i < 28; $i++) {
        $limiter->attempt('file-user', (string) $authorId, 30, 60);
    }
    $three = ['files[0]' => upload('1', '1.txt'), 'files[1]' => upload('2', '2.txt'), 'files[2]' => upload('3', '3.txt')];
    $response = multipart("/posts/{$first}", ['_method' => 'PUT', 'title' => 'x', 'body' => 'x'] + $three);
    verify($response['status'] === 429 && storedNames($pdo, $first) === [], 'Too many files must be blocked.');
    for ($i = 0; $i < 10; $i++) {
        verify(page('POST', '/posts', ['title' => "도배 {$suffix}", 'body' => 'x'])['status'] === 303, 'Posts within the limit must be accepted.');
    }
    $response = page('POST', '/posts', ['title' => "도배 {$suffix}", 'body' => '막힌 본문']);
    verify($response['status'] === 429 && str_contains($response['raw'], '>막힌 본문</textarea>'), 'Too many posts must be blocked without losing the text.');
    verify(page('POST', "/posts/{$first}", ['_method' => 'PUT', 'title' => "사과 {$suffix}", 'body' => 'x'])['status'] === 303, 'Text edits must stay possible.');
    pass('posts, comments and files are limited per member');

    // 이메일 변경
    verify(login($author, $password) === 303, 'The author must log in.');
    $oldEmail = $author . '@example.test';
    $newEmail = 'new_' . $suffix . '@example.test';
    $response = page('POST', '/account/email', ['email' => $newEmail, 'emailPassword' => 'wrong-password']);
    verify($response['status'] === 422 && lastMailLink($newEmail, '/account/email/confirm') === null, 'Changing the e-mail must require the password.');
    $response = page('POST', '/account/email', ['email' => $admin . '@example.test', 'emailPassword' => $password]);
    verify($response['status'] === 422 && str_contains($response['raw'], '이미 사용 중인 이메일입니다.'), 'E-mail addresses must stay unique.');
    verify(page('POST', '/account/email', ['email' => strtoupper($newEmail), 'emailPassword' => $password])['status'] === 303, 'The change request must be accepted.');
    verify(str_contains(page('GET', '/account')['raw'], $oldEmail), 'The e-mail must not change before confirmation.');
    $oldMails = mailCount($oldEmail);
    $link = (string) lastMailLink($newEmail, '/account/email/confirm');
    verify(page('GET', $link)['status'] === 200 && str_contains(page('GET', '/account')['raw'], $oldEmail), 'Opening the link must not change the e-mail.');
    verify(confirmLink($link)['status'] === 303 && confirmLink($link)['status'] === 400, 'The confirmation link must work once.');
    verify(str_contains(page('GET', '/account')['raw'], $newEmail), 'The e-mail must change after confirmation.');
    verify(mailCount($oldEmail) === $oldMails + 1, 'The previous address must be notified.');
    pass('e-mail changes need the password and a link sent to the new address');

    // 탈퇴
    $kept = $first;
    verify(page('POST', '/account/delete', ['deletePassword' => 'wrong-password'])['status'] === 422, 'Leaving must require the password.');
    $response = page('POST', '/account/delete', ['deletePassword' => $password]);
    verify($response['status'] === 303 && $response['headers']['location'] === '/', 'Leaving must log the user out.');
    verify(page('GET', '/account')['status'] === 303, 'The session must end.');
    $statement = $pdo->prepare('SELECT CONCAT_WS("|", login_id, display_name, email, password_hash) FROM users WHERE id = ?');
    $statement->execute([$authorId]);
    verify($statement->fetchColumn() === "deleted-{$authorId}|탈퇴한 회원|deleted-{$authorId}@invalid|", 'Personal data must be erased.');
    verify(login($author, $password) === 422 && login("deleted-{$authorId}", '') === 422, 'A closed account must not log in.');
    $response = page('GET', '/posts/' . $kept);
    verify($response['status'] === 200 && str_contains($response['raw'], '탈퇴한 회원') && !str_contains($response['raw'], $author), 'Posts must stay without the name.');
    signup($author, $password);
    pass('leaving erases personal data, keeps posts and frees the login ID');

    echo "\n{$passed} community checks passed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "[FAIL] {$exception->getMessage()} ({$exception->getLine()})\n");
    $exitCode = 1;
} finally {
    try {
        if (isset($pdo, $startedAt, $suffix)) {
            cleanUpBoard($pdo, $startedAt, ['author_' . $suffix, 'admin_' . $suffix, 'deleted-' . ($authorId ?? 0)]);
        }
    } catch (Throwable $cleanupError) {
        fwrite(STDERR, '[FAIL] Test cleanup: ' . $cleanupError->getMessage() . "\n");
        $exitCode = 1;
    }
    array_map('unlink', array_filter($temporaryFiles, 'is_file'));
    stopServer(isset($exitCode));
}

exit($exitCode ?? 0);
