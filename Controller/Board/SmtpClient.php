<?php

namespace Controller\Board;

use RuntimeException;

/**
 * 메일 한 통을 SMTP 서버로 보내는 작은 클라이언트입니다.
 *
 * ENCRYPTION: starttls(보통 587번 포트), tls(보통 465번 포트), none(Mailpit 같은 로컬 서버).
 * 서버 인증서를 항상 확인하고, 암호화하지 않은 연결에서는 비밀번호를 보내지 않습니다.
 */
final class SmtpClient
{
    /** @var resource|null */
    private $stream = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption = 'starttls',
        private readonly string $username = '',
        #[\SensitiveParameter] private readonly string $password = '',
        private readonly int $timeout = 10,
    ) {
        if ($host === '' || $port < 1 || $port > 65535 || !in_array($encryption, ['starttls', 'tls', 'none'], true)) {
            throw new RuntimeException('MAIL.SMTP_HOST, SMTP_PORT and SMTP_ENCRYPTION (starttls, tls, none) are required.');
        }
        if ($username !== '' && $encryption === 'none') {
            throw new RuntimeException('SMTP authentication requires SMTP_ENCRYPTION starttls or tls.');
        }
    }

    /**
     * @param string $message 헤더와 본문. 줄바꿈은 CRLF입니다.
     */
    public function send(string $from, string $to, string $message): void
    {
        foreach ([$from, $to] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('Invalid SMTP envelope address.');
            }
        }
        try {
            $this->connect();
            $this->command('MAIL FROM:<' . $from . '>', 250);
            $this->command('RCPT TO:<' . $to . '>', 250, 251);
            $this->command('DATA', 354);
            // 점으로 시작하는 줄은 본문의 끝으로 읽히지 않도록 점을 하나 더 붙입니다.
            $this->command(preg_replace('/^\./m', '..', rtrim($message, "\r\n")) . "\r\n.", 250);
            // 여기서부터는 이미 접수됐으므로 QUIT의 결과는 보지 않습니다.
            @fwrite($this->stream, "QUIT\r\n");
        } finally {
            if (is_resource($this->stream)) {
                fclose($this->stream);
            }
            $this->stream = null;
        }
    }

    private function connect(): void
    {
        $context = stream_context_create(['ssl' => ['peer_name' => $this->host, 'SNI_enabled' => true]]);
        $stream = @stream_socket_client(
            ($this->encryption === 'tls' ? 'tls://' : 'tcp://') . $this->host . ':' . $this->port,
            $code,
            $error,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($stream === false) {
            throw new RuntimeException('Unable to connect to the SMTP server: ' . ($error ?: 'TLS or network error'));
        }
        $this->stream = $stream;
        stream_set_timeout($stream, $this->timeout);

        $this->expect(220);
        $name = preg_replace('/[^A-Za-z0-9.-]/', '', (string) gethostname()) ?: 'localhost';
        $this->command('EHLO ' . $name, 250);
        if ($this->encryption === 'starttls') {
            $this->command('STARTTLS', 220);
            if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('SMTP STARTTLS failed. Check the server certificate and SMTP_HOST.');
            }
            $this->command('EHLO ' . $name, 250);
        }
        if ($this->username !== '') {
            $this->command('AUTH LOGIN', 334);
            $this->command(base64_encode($this->username), 334);
            $this->command(base64_encode($this->password), 235);
        }
    }

    private function command(string $line, int ...$codes): void
    {
        $data = $line . "\r\n";
        while ($data !== '') {
            $written = @fwrite($this->stream, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Lost the SMTP connection.');
            }
            $data = substr($data, $written);
        }
        $this->expect(...$codes);
    }

    private function expect(int ...$codes): void
    {
        do {
            $line = fgets($this->stream, 2048);
            if ($line === false) {
                throw new RuntimeException('The SMTP server closed the connection or timed out.');
            }
        } while (isset($line[3]) && $line[3] === '-');
        if (!in_array((int) substr($line, 0, 3), $codes, true)) {
            // 보낸 명령은 비밀번호일 수 있으므로 서버의 응답만 남깁니다.
            throw new RuntimeException('SMTP server replied: ' . trim($line));
        }
    }
}
