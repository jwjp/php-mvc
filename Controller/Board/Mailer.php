<?php

namespace Controller\Board;

/**
 * 인증·재설정 메일을 보냅니다.
 *
 * MAIL.TRANSPORT = log 이면 LOG_PATH 파일에 메일을 추가하고(개발용),
 * smtp 이면 SMTP 서버로, mail 이면 PHP mail()로 보냅니다. mail은 서버의 sendmail 설정이 필요합니다.
 */
final class Mailer
{
    public function __construct(private readonly array $environments)
    {
    }

    /**
     * 메일 본문에 넣을 절대 URL을 만듭니다.
     * 요청의 Host 헤더로 만들면 공격자가 링크 주소를 바꿀 수 있으므로 설정값만 사용합니다.
     */
    public function url(string $path): string
    {
        $base = $this->environments['APP']['BASE_URL'] ?? null;
        if (!is_string($base) || !preg_match('#^https?://[^/\s]+(/[^\s]*)?$#D', $base)) {
            throw new \RuntimeException('Set APP.BASE_URL to the absolute site URL to send e-mail links.');
        }
        return rtrim($base, '/') . $path;
    }

    public function send(string $to, string $subject, string $body): void
    {
        $mail = $this->environments['MAIL'] ?? [];
        $from = $mail['FROM'] ?? null;
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false
            || !is_string($from) || $from === '' || preg_match('/[\r\n]/', $from . $subject)) {
            throw new \InvalidArgumentException('Invalid e-mail recipient, sender or subject.');
        }

        $transport = $mail['TRANSPORT'] ?? 'log';
        if ($transport === 'log') {
            $this->appendToLog($mail['LOG_PATH'] ?? 'mail.log', $from, $to, $subject, $body);
            return;
        }
        if (!in_array($transport, ['smtp', 'mail'], true)) {
            throw new \RuntimeException('MAIL.TRANSPORT must be log, smtp or mail.');
        }

        // FROM은 "이름 <주소>" 또는 주소입니다. 이름은 한글일 수 있으므로 헤더용으로 변환합니다.
        if (!preg_match('/^(?:(.*?)\s*<([^<>]+)>|([^<>\s]+))$/D', trim($from), $match)) {
            throw new \InvalidArgumentException('MAIL.FROM must be an address or "Name <address>".');
        }
        $address = $match[3] ?? $match[2];
        $name = trim($match[1], " \"");
        $headers = [
            'From' => $name === '' ? $address : self::encode($name) . ' <' . $address . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];
        $encodedBody = chunk_split(base64_encode($body));
        if ($transport === 'mail') {
            if (!mail($to, self::encode($subject), $encodedBody, $headers)) {
                throw new \RuntimeException('PHP mail() could not send the message.');
            }
            return;
        }

        $headers += [
            'To' => $to,
            'Subject' => self::encode($subject),
            'Date' => date(DATE_RFC2822),
            'Message-ID' => '<' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($address, '@') ?: '@localhost', 1) . '>',
        ];
        $lines = [];
        foreach ($headers as $header => $value) {
            $lines[] = $header . ': ' . $value;
        }
        $client = new SmtpClient(
            (string) ($mail['SMTP_HOST'] ?? ''),
            (int) ($mail['SMTP_PORT'] ?? 587),
            // INI에서 따옴표 없는 none은 빈 값으로 읽힙니다.
            ($mail['SMTP_ENCRYPTION'] ?? 'starttls') ?: 'none',
            (string) ($mail['SMTP_USERNAME'] ?? ''),
            (string) ($mail['SMTP_PASSWORD'] ?? '')
        );
        $client->send($address, $to, implode("\r\n", $lines) . "\r\n\r\n" . $encodedBody);
    }

    /** 한글이 들어간 헤더 값을 MIME 형식으로 바꿉니다. */
    private static function encode(string $value): string
    {
        return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
    }

    private function appendToLog(string $path, string $from, string $to, string $subject, string $body): void
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        if (!preg_match('#^([A-Za-z]:)?[\\\\/]#', $path)) {
            $path = $root . '/' . $path;
        }
        $message = "=== " . date('c') . " ===\nFrom: {$from}\nTo: {$to}\nSubject: {$subject}\n\n{$body}\n\n";
        if (file_put_contents($path, $message, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write MAIL.LOG_PATH.');
        }
    }
}
