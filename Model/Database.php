<?php

namespace Model;

use PDO;
use RuntimeException;

/**
 * PDO 연결을 만듭니다.
 *
 * 한 요청에서 Model을 여러 개 만들어도 같은 DB 설정이면 연결 하나를 함께 씁니다.
 */
final class Database
{
    /** @var array<string, PDO> */
    private static array $shared = [];

    public static function shared(array $environments): PDO
    {
        $key = hash('sha256', serialize([$environments['DATABASE'] ?? null, date('P')]));
        return self::$shared[$key] ??= self::connect($environments);
    }

    /**
     * 새 연결을 만듭니다. DB를 처음 만들 때는 $selectDatabase를 false로 둡니다.
     */
    public static function connect(array $environments, bool $selectDatabase = true): PDO
    {
        $database = $environments['DATABASE'] ?? [];
        foreach (['HOST', 'DBNAME', 'USERNAME', 'PASSWORD'] as $key) {
            if (!isset($database[$key])) {
                throw new RuntimeException("DATABASE.{$key} 환경설정이 필요합니다.", 500);
            }
        }

        $pdo = new PDO(
            'mysql:host=' . $database['HOST'] . ';port=' . ($database['PORT'] ?? 3306)
                . ($selectDatabase ? ';dbname=' . $database['DBNAME'] : '') . ';charset=utf8mb4',
            (string) $database['USERNAME'],
            (string) $database['PASSWORD'],
            [
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        // DB 서버의 시간대가 달라도 NOW()와 PHP date()가 같은 시각을 쓰게 합니다.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
        return $pdo;
    }
}
