<?php

namespace Controller;

/**
 * 응답을 보낸 뒤 실행할 작업입니다. 메일 전송처럼 느린 일을 사용자가 기다리지 않게 합니다.
 *
 * 별도 큐가 아니라 같은 PHP 프로세스에서 이어서 실행하므로, 꼭 성공해야 하는 작업에는 쓰지 마세요.
 * 실패는 응답에 드러나지 않고 서버 로그에만 남습니다.
 */
final class AfterResponse
{
    public static function run(callable $task): void
    {
        register_shutdown_function(static function () use ($task): void {
            // 세션을 잡고 있으면 같은 사용자의 다음 요청이 기다립니다.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            self::finish();
            try {
                $task();
            } catch (\Throwable $exception) {
                error_log('After-response task failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            }
        });
    }

    private static function finish(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        // PHP-FPM이 아니면 길이를 알려 클라이언트가 연결 종료를 기다리지 않게 합니다.
        if (!headers_sent() && ob_get_level() === 1) {
            header('Content-Length: ' . ob_get_length());
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}
