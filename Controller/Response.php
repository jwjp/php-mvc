<?php

namespace Controller;

final class Response
{
    /**
     * @param array<string, string> $headers 추가로 보낼 응답 헤더
     */
    private function __construct(
        public readonly string $body,
        public readonly int $status,
        public readonly string $contentType,
        public readonly array $headers = [],
        public readonly ?string $file = null
    ) {
        if ($status < 200 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP response status.');
        }
        foreach ($headers as $name => $value) {
            if (!preg_match('/^[A-Za-z0-9-]+$/D', $name) || preg_match('/[\r\n\0]/', $value)) {
                throw new \InvalidArgumentException('Invalid HTTP response header.');
            }
        }
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ), $status, 'application/json; charset=UTF-8');
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($html, $status, 'text/html; charset=UTF-8', $headers);
    }

    /**
     * 같은 사이트 안의 경로로 이동합니다. 폼 처리 뒤에는 303으로 GET 화면을 다시 엽니다.
     */
    public static function redirect(string $path, int $status = 303): self
    {
        if (!in_array($status, [301, 302, 303, 307, 308], true)) {
            throw new \InvalidArgumentException('Redirect status must be 301, 302, 303, 307 or 308.');
        }
        // 외부 주소로 보내지 않도록 "/"로 시작하는 사이트 내부 경로만 받습니다.
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            throw new \InvalidArgumentException('Redirect target must be a local path.');
        }
        return new self('', $status, 'text/html; charset=UTF-8', ['Location' => $path]);
    }

    /**
     * 파일을 메모리에 올리지 않고 보냅니다. $inline이 false이면 브라우저가 열지 않고 내려받습니다.
     */
    public static function file(string $path, string $contentType, string $name, bool $inline = false): self
    {
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
        return new self('', 200, $contentType, [
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')
                . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            // 올린 파일이 이 사이트의 페이지처럼 동작하지 못하게 합니다.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=300',
        ], $path);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Content-Type: ' . $this->contentType);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD' && !in_array($this->status, [204, 304], true)) {
            if ($this->file !== null) {
                // 받는 동안 같은 사용자의 다른 요청이 세션을 기다리지 않게 합니다.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                readfile($this->file);
                return;
            }
            echo $this->body;
        }
    }
}
