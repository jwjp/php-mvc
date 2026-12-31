<?php

namespace Model\Board;

use Model\Model;
use PDO;
use PDOException;

/**
 * 글과 댓글 신고. comment_id가 0이면 글 자체에 대한 신고입니다.
 */
class ReportModel extends Model
{
    public const REASON_MAX = 300;

    /** 아직 처리하지 않았고 대상이 남아 있는 신고입니다. 글이나 댓글을 지우면 목록에서 저절로 빠집니다. */
    private const OPEN = 'FROM reports r
         JOIN posts p ON p.id = r.post_id AND p.deleted_at IS NULL
         LEFT JOIN comments c ON c.id = r.comment_id
         WHERE r.resolved_at IS NULL AND (r.comment_id = 0 OR (c.id IS NOT NULL AND c.deleted_at IS NULL))';

    /** 신고를 추가합니다. 이미 신고한 대상이면 false입니다. */
    public function add(int $userId, int $postId, int $commentId, string $reason): bool
    {
        try {
            $this->queryBuilder()->table('reports')->insert([
                'user_id' => $userId, 'post_id' => $postId, 'comment_id' => $commentId, 'reason' => $reason,
            ])->exec();
        } catch (PDOException $exception) {
            // 1062: 같은 대상을 다시 신고한 경우입니다.
            if (($exception->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw $exception;
        }
        return true;
    }

    public function openCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) ' . self::OPEN)->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>> 오래된 신고부터
     */
    public function open(int $limit = 50): array
    {
        $statement = $this->pdo->prepare(
            'SELECT r.id, r.post_id, r.comment_id, r.reason, r.created_at, p.title, c.body AS comment,
                (SELECT login_id FROM users WHERE id = r.user_id) AS reporter,
                (SELECT login_id FROM users WHERE id = COALESCE(c.user_id, p.user_id)) AS author
             ' . self::OPEN . ' ORDER BY r.id LIMIT :limit'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    /** 같은 대상에 대한 신고를 모두 처리한 것으로 표시합니다. 없는 신고면 false입니다. */
    public function resolve(int $id): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE reports r JOIN reports target ON target.id = :id
             SET r.resolved_at = NOW()
             WHERE r.post_id = target.post_id AND r.comment_id = target.comment_id AND r.resolved_at IS NULL'
        );
        $statement->execute([':id' => $id]);
        return $statement->rowCount() > 0;
    }
}
