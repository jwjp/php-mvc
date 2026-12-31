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
    verify(page('GET', (string) lastMailLink($loginId . '@example.test', '/verify-email'))['status'] === 303, 'Verification must succeed.');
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
    $html = '<script>alert(1)</script>';
    foreach ([
        'virus.php' => ['<?php echo 1;', '첨부할 수 없는 형식'],
        'page.html' => [$html, '첨부할 수 없는 형식'],
        'image.svg' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', '첨부할 수 없는 형식'],
        'fake.png' => [$html, '내용이 확장자와 다릅니다'],
        'empty.txt' => ['', '빈 파일'],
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
        'title' => "첨부 {$suffix}", 'body' => 'x', 'files[0]' => upload($png, '그림.png'), 'files[1]' => upload($html, '../../문서 1.txt'),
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
    verify($response['raw'] === $png && $response['contentType'] === 'image/png' && str_starts_with($response['headers']['content-disposition'], 'inline;'), 'Images must be served unchanged.');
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
    verify(page('GET', $link)['status'] === 303 && page('GET', $link)['status'] === 400, 'The confirmation link must work once.');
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
