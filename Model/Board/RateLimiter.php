<?php

namespace Model\Board;

use Model\Model;

/**
 * 일정 시간 안의 시도 횟수를 제한합니다. 로그인, 가입, 메일 요청, 글쓰기에 사용합니다.
 *
 * 아이디·IP 원문 대신 해시만 저장하고, 시간 비교는 DB의 NOW()로 통일합니다.
 */
class RateLimiter extends Model
{
    private static function hash(string $bucket, string $key): string
    {
        return hash('sha256', $bucket . "\0" . $key);
    }

    /**
     * 시도를 먼저 기록한 뒤 셉니다. 제한을 넘었으면 기록을 되돌리고 null을 반환합니다.
     *
     * 세고 나서 기록하면, 동시에 보낸 요청이 모두 "아직 제한 전"으로 보여 제한을 넘길 수 있습니다.
     * 막힌 시도는 남기지 않으므로 계속 시도해도 잠기는 시간이 늘어나지 않습니다.
     *
     * @return int|null 시도 ID. 성공해서 세지 않아도 되는 시도는 release()로 지웁니다.
     */
    public function attempt(string $bucket, string $key, int $max, int $minutes): ?int
    {
        $hash = self::hash($bucket, $key);
        $this->pdo->prepare('INSERT INTO rate_limits (bucket, key_hash) VALUES (:bucket, :key_hash)')
            ->execute([':bucket' => $bucket, ':key_hash' => $hash]);
        $id = (int) $this->pdo->lastInsertId();

        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rate_limits
             WHERE bucket = :bucket AND key_hash = :key_hash AND created_at > NOW() - INTERVAL :minutes MINUTE'
        );
        $statement->bindValue(':bucket', $bucket);
        $statement->bindValue(':key_hash', $hash);
        $statement->bindValue(':minutes', $minutes, \PDO::PARAM_INT);
        $statement->execute();
        if ((int) $statement->fetchColumn() > $max) {
            $this->release($id);
            return null;
        }

        // 하루 지난 기록은 조금씩 지웁니다. 별도 cron 없이 테이블이 계속 커지지 않게 합니다.
        $this->pdo->exec('DELETE FROM rate_limits WHERE created_at < NOW() - INTERVAL 1 DAY LIMIT 100');
        return $id;
    }

    public function release(int $id): void
    {
        $this->pdo->prepare('DELETE FROM rate_limits WHERE id = :id')->execute([':id' => $id]);
    }

    public function clear(string $bucket, string $key): void
    {
        $this->pdo->prepare('DELETE FROM rate_limits WHERE bucket = :bucket AND key_hash = :key_hash')
            ->execute([':bucket' => $bucket, ':key_hash' => self::hash($bucket, $key)]);
    }
}
