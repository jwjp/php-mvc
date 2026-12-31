<?php

namespace Model;

use PDO;
use PDOException;
use RuntimeException;

/**
 * database/migrations의 SQL 파일을 이름 순서대로 한 번씩 실행합니다.
 *
 * MySQL의 DDL은 롤백되지 않습니다. 중간에 실패해도 다시 실행할 수 있도록
 * 파일 하나에는 ALTER 하나 또는 CREATE TABLE IF NOT EXISTS만 넣으세요.
 */
final class Migrator
{
    private const LOCK = 'php-mvc-migrate';

    public function __construct(private readonly PDO $pdo, private readonly string $directory)
    {
    }

    /** DB에 연결합니다. DB가 없으면 만듭니다. */
    public static function connect(array $environments): PDO
    {
        try {
            return Database::connect($environments);
        } catch (PDOException $exception) {
            // 1049: Unknown database
            if (($exception->errorInfo[1] ?? $exception->getCode()) !== 1049) {
                throw $exception;
            }
        }
        $name = (string) $environments['DATABASE']['DBNAME'];
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $name)) {
            throw new RuntimeException('DATABASE.DBNAME에는 영문, 숫자, 밑줄, 하이픈만 쓸 수 있습니다.');
        }
        Database::connect($environments, false)->exec(
            "CREATE DATABASE IF NOT EXISTS `{$name}` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci"
        );
        return Database::connect($environments);
    }

    /**
     * @return array<string, bool> 파일 이름 => 실행했는지 여부
     */
    public function status(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                name VARCHAR(100) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $applied = $this->pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $status = [];
        $files = glob($this->directory . '/*.sql') ?: throw new RuntimeException('마이그레이션 파일이 없습니다.');
        sort($files);
        foreach ($files as $file) {
            $status[basename($file)] = in_array(basename($file), $applied, true);
        }
        return $status;
    }

    /**
     * 아직 실행하지 않은 파일을 실행하고 그 이름을 반환합니다.
     *
     * @return list<string>
     */
    public function migrate(): array
    {
        // 서버 여러 대가 동시에 배포돼도 한 번만 실행합니다.
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([self::LOCK]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('다른 마이그레이션이 실행 중입니다.');
        }
        try {
            $done = [];
            foreach ($this->status() as $name => $applied) {
                if ($applied) {
                    continue;
                }
                foreach (self::statements((string) file_get_contents($this->directory . '/' . $name)) as $sql) {
                    $this->pdo->exec($sql);
                }
                $this->pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
                $done[] = $name;
            }
            return $done;
        } finally {
            $this->pdo->prepare('DO RELEASE_LOCK(?)')->execute([self::LOCK]);
        }
    }

    /**
     * 줄 끝의 세미콜론으로 SQL 문을 나눕니다. "--"로 시작하는 줄은 주석입니다.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', str_replace("\r\n", "\n", $sql));
        return array_values(array_filter(array_map('trim', preg_split('/;[ \t]*(?:\n|$)/', $sql)), static fn (string $part): bool => $part !== ''));
    }
}
