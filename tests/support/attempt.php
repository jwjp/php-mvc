<?php

// RateLimiter를 여러 프로세스에서 동시에 호출할 때 쓰는 작업자입니다. 허용되면 1을 출력합니다.
require dirname(__DIR__, 2) . '/Variety/resources/libs/vendor/autoload.php';

[, $configPath, $key, $max, $startAt] = $argv;
$limiter = new Model\Board\RateLimiter(parse_ini_file($configPath, true, INI_SCANNER_TYPED));
// 모든 작업자가 연결을 마친 뒤 같은 시각에 시작합니다.
while (microtime(true) < (float) $startAt) {
    usleep(500);
}
echo $limiter->attempt('test', $key, (int) $max, 15) === null ? '0' : '1';
