<?php

// 메일 한 통을 받아 주고받은 내용을 파일에 남기는 시험용 SMTP 서버입니다.
// 사용: php fake-smtp.php <기록 파일> [거부할 명령]
[, $logPath] = $argv;
$reject = $argv[2] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $error) ?: exit(1);
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n";

$client = stream_socket_accept($server, 15) ?: exit(1);
stream_set_timeout($client, 5);
$log = '';
$data = false;
fwrite($client, "220 fake ready\r\n");
while (($line = fgets($client)) !== false) {
    $log .= $line;
    if ($data) {
        if ($line === ".\r\n") {
            $data = false;
            fwrite($client, "250 queued\r\n");
        }
        continue;
    }
    $command = strtoupper(strtok(trim($line), ' :'));
    if ($reject !== '' && $command === $reject) {
        fwrite($client, "550 rejected\r\n");
        continue;
    }
    if ($command === 'QUIT') {
        fwrite($client, "221 bye\r\n");
        break;
    }
    if ($command === 'DATA') {
        $data = true;
        fwrite($client, "354 go ahead\r\n");
        continue;
    }
    fwrite($client, $command === 'EHLO' ? "250-fake\r\n250-SIZE 1000000\r\n250 8BITMIME\r\n" : "250 ok\r\n");
}
file_put_contents($logPath, $log);
