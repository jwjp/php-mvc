<?php

declare(strict_types=1);

// 관리 명령. 예: php bin/console.php migrate

use Controller\Router;
use Model\Board\AttachmentStorage;
use Model\Board\PostModel;
use Model\Board\UserModel;
use Model\Database;
use Model\Migrator;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$usage = <<<'TEXT'
사용법: php bin/console.php <명령>

  migrate            DB를 만들고 아직 실행하지 않은 마이그레이션을 실행
  migrate:status     마이그레이션 실행 여부
  routes             등록된 라우트 목록
  user:role <아이디> <member|admin>
                     회원의 역할 변경. admin은 모든 글과 댓글을 삭제할 수 있음
  prune              만료된 메일 토큰, 오래된 시도 기록, 처리한 지 30일 지난 신고,
                     삭제한 지 30일 지난 글과 댓글, 첨부 파일을 완전히 삭제

TEXT;

$autoload = $root . '/Variety/resources/libs/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "먼저 composer --working-dir=Variety/resources/libs install 을 실행하세요.\n");
    exit(1);
}
require $autoload;

/** 웹 요청(index.php)과 같은 설정 파일을 읽습니다. */
$environments = static function () use ($root): array {
    $path = getenv('PHP_MVC_CONFIG') ?: $root . '/.sample.ini';
    $ini = is_file($path) ? parse_ini_file($path, true, INI_SCANNER_TYPED) : false;
    if ($ini === false) {
        throw new RuntimeException('.sample.ini.example을 .sample.ini로 복사하고 DB 정보를 입력하세요.');
    }
    date_default_timezone_set($ini['APP']['TIMEZONE'] ?? 'UTC');
    return $ini;
};

try {
    switch ($argv[1] ?? 'help') {
        case 'migrate':
            $done = (new Migrator(Migrator::connect($environments()), $root . '/database/migrations'))->migrate();
            echo $done === [] ? "실행할 마이그레이션이 없습니다.\n" : implode('', array_map(static fn (string $name): string => "실행함: {$name}\n", $done));
            break;

        case 'migrate:status':
            foreach ((new Migrator(Database::connect($environments()), $root . '/database/migrations'))->status() as $name => $applied) {
                echo ($applied ? '[실행함] ' : '[대기]   ') . $name . "\n";
            }
            break;

        case 'routes':
            foreach (Router::routes() as $route) {
                printf("%-7s %-34s %s::%s\n", $route['method'], $route['path'], $route['class'], $route['action']);
            }
            break;

        case 'user:role':
            if (!isset($argv[2], $argv[3])) {
                throw new RuntimeException('php bin/console.php user:role <아이디> <member|admin>');
            }
            if (!(new UserModel($environments()))->setRole($argv[2], $argv[3])) {
                throw new RuntimeException("'{$argv[2]}' 회원을 찾을 수 없습니다.");
            }
            echo "{$argv[2]} 회원의 역할을 {$argv[3]}(으)로 바꿨습니다.\n";
            break;

        case 'prune':
            $config = $environments();
            $pdo = Database::connect($config);
            // 재전송 간격 확인(sentRecently)에 최근 토큰이 필요하므로 하루가 지난 것만 지웁니다.
            $tokens = $pdo->exec('DELETE FROM auth_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY OR used_at < NOW() - INTERVAL 1 DAY');
            $attempts = $pdo->exec('DELETE FROM rate_limits WHERE created_at < NOW() - INTERVAL 1 DAY');
            $storage = new AttachmentStorage($config);
            $files = 0;
            while (($names = (new PostModel($config))->pruneAttachments(30)) !== []) {
                array_map($storage->delete(...), $names);
                $files += count($names);
            }
            $posts = (new PostModel($config))->pruneDeleted(30);
            $reports = $pdo->exec('DELETE FROM reports WHERE resolved_at < NOW() - INTERVAL 30 DAY');
            echo "메일 토큰 {$tokens}개, 시도 기록 {$attempts}개, 신고 {$reports}개, 글과 댓글 {$posts}개, 첨부 파일 {$files}개를 지웠습니다.\n";
            break;

        case 'help':
        case '--help':
            echo $usage;
            break;

        default:
            fwrite(STDERR, "알 수 없는 명령입니다: {$argv[1]}\n\n" . $usage);
            exit(1);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, '오류: ' . $exception->getMessage() . "\n");
    exit(1);
}
