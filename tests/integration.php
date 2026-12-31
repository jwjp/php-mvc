<?php

declare(strict_types=1);

// 웹서버 없이 MySQL과 로컬 프로세스만으로 마이그레이션, DB 연결, 시도 제한, SMTP 전송을 확인합니다.

use Controller\Board\HumanCheck;
use Controller\Board\Mailer;
use Model\Board\RateLimiter;
use Model\Database;
use Model\Migrator;

require __DIR__ . '/support/http.php';

date_default_timezone_set($config['APP']['TIMEZONE'] ?? 'UTC');
$testKey = 'integration-' . bin2hex(random_bytes(6));

/** 시험용 SMTP 서버로 메일을 보내고 서버가 받은 내용을 반환합니다. */
function sendThroughFakeSmtp(string $reject = ''): string
{
    global $testKey;
    $logPath = tempnam(sys_get_temp_dir(), 'php-mvc-smtp-');
    $process = proc_open([PHP_BINARY, __DIR__ . '/support/fake-smtp.php', $logPath, $reject], [1 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'Unable to start the fake SMTP server.');
    try {
        $port = (int) fgets($pipes[1]);
        verify($port > 0, 'The fake SMTP server did not report its port.');
        (new Mailer(['MAIL' => [
            'TRANSPORT' => 'smtp', 'FROM' => '"게시판" <no-reply@example.test>',
            'SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => $port, 'SMTP_ENCRYPTION' => 'none',
        ]]))->send('user@example.test', '한글 제목', "첫 줄\n{$testKey}");
    } finally {
        fclose($pipes[1]);
        proc_close($process);
        $log = (string) file_get_contents($logPath);
        unlink($logPath);
    }
    return $log;
}

try {
    // 마이그레이션: 새 DB를 만들고 두 번 실행합니다.
    $temporary = $config;
    $temporary['DATABASE']['DBNAME'] = 'php_mvc_migrate_' . bin2hex(random_bytes(4));
    $migrator = new Migrator($migratePdo = Migrator::connect($temporary), $root . '/database/migrations');
    verify(!in_array(true, $migrator->status(), true), 'A new database must have no applied migrations.');
    $done = $migrator->migrate();
    verify($done !== [] && $done === array_keys($migrator->status()), 'All migrations must run in file order.');
    verify($migrator->migrate() === [], 'Migrations must run once.');
    // 기록이 없는 기존 DB(예전 schema.sql로 만든 DB)에서도 첫 파일은 다시 실행할 수 있어야 합니다.
    $migratePdo->exec("DELETE FROM schema_migrations WHERE name = '001_initial.sql'");
    verify($migrator->migrate() === ['001_initial.sql'], 'The initial migration must be safe on an existing schema.');
    pass('migrations create the database, run once and accept an existing schema');

    // DB 연결 공유와 시간대
    verify(Database::shared($config) === Database::shared($config), 'Models must share one connection per request.');
    $pdo = Database::shared($config);
    $offset = (int) $pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn();
    verify(abs($offset - (int) (date('Z') / 60)) <= 1, 'NOW() must use the application timezone.');
    pass('models share one connection that uses the application timezone');

    // 시도 제한: 동시에 12번 시도해도 5번을 넘지 않습니다.
    $limiter = new RateLimiter($config);
    $startAt = (string) (microtime(true) + 1.5);
    $workers = [];
    for ($i = 0; $i < 12; $i++) {
        $process = proc_open([PHP_BINARY, __DIR__ . '/support/attempt.php', $configPath, $testKey, '5', $startAt], [1 => ['pipe', 'w']], $pipes);
        $workers[] = [$process, $pipes[1]];
    }
    $allowed = 0;
    foreach ($workers as [$process, $pipe]) {
        $output = trim((string) stream_get_contents($pipe));
        fclose($pipe);
        verify(proc_close($process) === 0 && in_array($output, ['0', '1'], true), 'A rate limit worker failed: ' . $output);
        $allowed += (int) $output;
    }
    verify($allowed <= 5, "Concurrent attempts must not exceed the limit ({$allowed} allowed).");
    $limiter->clear('test', $testKey);
    for ($i = 0; $i < 5; $i++) {
        $last = $limiter->attempt('test', $testKey, 5, 15);
        verify($last !== null, 'Attempts within the limit must be allowed.');
    }
    verify($limiter->attempt('test', $testKey, 5, 15) === null, 'The sixth attempt must be blocked.');
    $limiter->release($last);
    verify($limiter->attempt('test', $testKey, 5, 15) !== null, 'Blocked attempts must not count, and released ones must free a slot.');
    pass('rate limits hold under concurrent attempts');

    // SMTP
    $log = sendThroughFakeSmtp();
    verify(str_contains($log, "MAIL FROM:<no-reply@example.test>\r\n") && str_contains($log, "RCPT TO:<user@example.test>\r\n"), 'The SMTP envelope is wrong.');
    verify(str_contains($log, 'Subject: ' . mb_encode_mimeheader('한글 제목', 'UTF-8', 'B')) && preg_match('/^From: =\?UTF-8\?B\?[^ ]+ <no-reply@example\.test>\r$/m', $log) === 1, 'Korean headers must be encoded.');
    $body = base64_decode(explode("\r\n.\r\n", explode("\r\n\r\n", $log, 2)[1])[0]);
    verify($body === "첫 줄\n{$testKey}", 'The SMTP body must be delivered unchanged.');
    try {
        sendThroughFakeSmtp('RCPT');
        verify(false, 'A rejected recipient must fail.');
    } catch (RuntimeException $exception) {
        verify(str_contains($exception->getMessage(), '550 rejected'), 'The SMTP error must include the server reply: ' . $exception->getMessage());
    }
    pass('SMTP delivers encoded mail and reports rejected recipients');

    // Turnstile 확인. 시험용 서버는 response가 ok일 때만 성공을 돌려줍니다.
    $port = findFreePort();
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/support/fake-turnstile.php'], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !($socket = @fsockopen('127.0.0.1', $port)); $i++) {
            usleep(100_000);
        }
        $keys = ['TURNSTILE' => ['SITE_KEY' => 'site', 'SECRET_KEY' => 'secret']];
        $check = new HumanCheck($keys, "http://127.0.0.1:{$port}/");
        verify($check->error('', 'ok', '192.0.2.1') === null, 'A confirmed visitor must pass.');
        verify($check->error('', 'bad', '192.0.2.1') !== null && $check->error('', '', '192.0.2.1') !== null && $check->error('x', 'ok', '192.0.2.1') !== null, 'Failed checks must be rejected.');
        verify($check->error('', 'broken', '192.0.2.1') !== null && (new HumanCheck($keys, 'http://127.0.0.1:1/'))->error('', 'ok', '192.0.2.1') !== null, 'Signups must stop while the service is unavailable.');
        verify((new HumanCheck([]))->error('', '', '192.0.2.1') === null && (new HumanCheck([]))->headers() === [], 'Turnstile must be optional.');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
    pass('signups are checked by Turnstile only when it is configured');

    echo "\n{$passed} integration checks passed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "[FAIL] {$exception->getMessage()}\n");
    $exitCode = 1;
} finally {
    if (isset($migratePdo)) {
        $migratePdo->exec('DROP DATABASE IF EXISTS `' . $temporary['DATABASE']['DBNAME'] . '`');
    }
    if (isset($limiter)) {
        $limiter->clear('test', $testKey);
    }
}

exit($exitCode ?? 0);
