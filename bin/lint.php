<?php

// 저장소의 PHP 파일을 모두 문법 검사합니다. Composer 의존성은 제외합니다.
$root = dirname(__DIR__);
$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'vendor', 'storage'], true)
));
$paths = [];
foreach ($files as $file) {
    if ($file->getExtension() === 'php') {
        $paths[] = $file->getPathname();
    }
}
$failed = 0;
// PHP를 파일마다 새로 띄우므로 8개씩 동시에 검사합니다.
foreach (array_chunk($paths, 8) as $chunk) {
    $running = [];
    foreach ($chunk as $path) {
        $process = proc_open([PHP_BINARY, '-l', $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $running[] = [$process, $pipes];
    }
    foreach ($running as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            $failed++;
            fwrite(STDERR, $output);
        }
    }
}
echo count($paths) . " files checked, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
