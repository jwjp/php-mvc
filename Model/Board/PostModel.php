<?php

namespace Model\Board;

use Model\Model;
use Model\QueryBuilder;
use PDO;

/**
 * 게시글과 댓글.
 *
 * 목록과 단순 변경은 QueryBuilder로, 행 잠금이 필요한 쿼리는 PDO로 작성했습니다.
 * 삭제는 deleted_at을 채우는 soft delete입니다.
 */
class PostModel extends Model
{
    public const TITLE_MAX = 100;
    public const BODY_MAX = 5000;
    public const COMMENT_MAX = 500;

    /**
     * @return array<string, string>
     */
    public static function postErrors(mixed &$title, mixed &$body): array
    {
        $errors = [];
        if (($message = Text::check($title, '제목', self::TITLE_MAX)) !== null) {
            $errors['title'] = $message;
        } elseif (str_contains($title, "\n")) {
            $errors['title'] = '제목은 한 줄로 입력하세요.';
        }
        if (($message = Text::check($body, '본문', self::BODY_MAX)) !== null) {
            $errors['body'] = $message;
        }
        return $errors;
    }

    /**
     * @return array<string, string>
     */
    public static function commentErrors(mixed &$body): array
    {
        $message = Text::check($body, '댓글', self::COMMENT_MAX);
        return $message === null ? [] : ['body' => $message];
    }

    /**
     * 최신 글부터 한 페이지를 반환합니다. 검색어의 모든 단어가 제목이나 본문에 있는 글만 찾습니다.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function page(int $page, int $perPage, string $query = ''): array
    {
        $patterns = Text::searchPatterns($query);
        $filter = static function (QueryBuilder $qb) use ($patterns): QueryBuilder {
            $qb->where('p.deleted_at', '=', null);
            foreach ($patterns as $pattern) {
                $qb->where('p.title', 'LIKE', $pattern, 'OR')->where('p.body', 'LIKE', $pattern, 'END OR');
            }
            return $qb;
        };

        $qb = $this->queryBuilder();
        $total = (int) $filter($qb->table('posts p')->select('COUNT(*) AS total'))->exec()[0]['total'];

        $items = $filter($qb->table('posts p')
            ->select('p.id', 'p.title', 'p.created_at', 'u.display_name AS author')
            ->join('users u', 'INNER', 'u.id', '=', 'p.user_id'))
            ->orderBy('p.id', 'DESC')
            ->limit($perPage)
            ->offset(($page - 1) * $perPage)
            ->exec();
        if ($items === []) {
            return ['items' => [], 'total' => $total];
        }

        // 글마다 댓글 수를 따로 세지 않고(N+1 쿼리), 이 페이지의 글을 한 번에 집계합니다.
        $counts = [];
        $rows = $qb->table('comments')
            ->select('post_id', 'COUNT(*) AS total')
            ->where('post_id', 'IN', array_map(static fn (array $item): int => (int) $item['id'], $items))
            ->where('deleted_at', '=', null)
            ->groupBy('post_id')
            ->exec();
        foreach ($rows as $row) {
            $counts[(int) $row['post_id']] = (int) $row['total'];
        }
        foreach ($items as &$item) {
            $item['comment_count'] = $counts[(int) $item['id']] ?? 0;
        }
        unset($item);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $rows = $this->queryBuilder()->table('posts p')
            ->select('p.id', 'p.user_id', 'p.title', 'p.body', 'p.created_at', 'p.updated_at', 'u.display_name AS author', 'u.login_id AS author_login_id')
            ->join('users u', 'INNER', 'u.id', '=', 'p.user_id')
            ->where('p.id', '=', $id)
            ->where('p.deleted_at', '=', null)
            ->exec();
        return $rows[0] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $attachments AttachmentStorage::store()의 결과
     */
    public function create(int $userId, string $title, string $body, array $attachments = []): int
    {
        return $this->queryBuilder()->transaction(function (QueryBuilder $qb) use ($userId, $title, $body, $attachments): int {
            $id = (int) $qb->table('posts')
                ->insert(['user_id' => $userId, 'title' => $title, 'body' => $body])
                ->exec();
            $this->addAttachments($qb, $id, $attachments);
            return $id;
        });
    }

    /**
     * 글을 고치고 첨부 파일을 추가하거나 뺍니다.
     *
     * @param list<array<string, mixed>> $added AttachmentStorage::store()의 결과
     * @param list<int> $removedIds 뺄 첨부 파일 ID
     */
    public function update(int $id, string $title, string $body, array $added = [], array $removedIds = []): void
    {
        $this->queryBuilder()->transaction(function (QueryBuilder $qb) use ($id, $title, $body, $added, $removedIds): void {
            $qb->table('posts')
                ->update(['title' => $title, 'body' => $body])
                ->where('id', '=', $id)
                ->where('deleted_at', '=', null)
                ->exec();
            if ($removedIds !== []) {
                $qb->table('attachments')->delete()->where('post_id', '=', $id)->where('id', 'IN', $removedIds)->exec();
            }
            $this->addAttachments($qb, $id, $added);
        });
    }

    private function addAttachments(QueryBuilder $qb, int $postId, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            $qb->table('attachments')->insert(['post_id' => $postId] + $attachment)->exec();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attachments(int $postId): array
    {
        return $this->queryBuilder()->table('attachments')
            ->select('id', 'stored_name', 'original_name', 'mime', 'size')
            ->where('post_id', '=', $postId)
            ->orderBy('id')
            ->exec();
    }

    /**
     * 삭제된 글의 첨부 파일은 찾지 않습니다.
     *
     * @return array<string, mixed>|null
     */
    public function findAttachment(int $id): ?array
    {
        $rows = $this->queryBuilder()->table('attachments a')
            ->select('a.stored_name', 'a.original_name', 'a.mime')
            ->join('posts p', 'INNER', 'p.id', '=', 'a.post_id')
            ->where('a.id', '=', $id)
            ->where('p.deleted_at', '=', null)
            ->exec();
        return $rows[0] ?? null;
    }

    /**
     * 삭제한 지 오래된 글의 첨부 파일을 지우고 저장된 이름을 반환합니다. 콘솔의 prune 명령이 사용합니다.
     *
     * @return list<string>
     */
    public function pruneAttachments(int $days): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.id, a.stored_name FROM attachments a JOIN posts p ON p.id = a.post_id
             WHERE p.deleted_at < NOW() - INTERVAL :days DAY ORDER BY a.id LIMIT 1000'
        );
        $statement->bindValue(':days', $days, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        if ($rows !== []) {
            $this->queryBuilder()->table('attachments')->delete()
                ->where('id', 'IN', array_map(static fn (array $row): int => (int) $row['id'], $rows))->exec();
        }
        return array_column($rows, 'stored_name');
    }

    /**
     * 삭제한 지 오래된 글과 댓글을 DB에서 완전히 지웁니다. 첨부 파일이 남은 글은 pruneAttachments() 뒤에 지웁니다.
     *
     * @return int 지운 글과 댓글 수
     */
    public function pruneDeleted(int $days): int
    {
        $queries = [
            'DELETE r FROM reports r JOIN comments c ON c.id = r.comment_id WHERE c.deleted_at < NOW() - INTERVAL :days DAY',
            'DELETE FROM comments WHERE deleted_at < NOW() - INTERVAL :days DAY',
            // 신고는 외래 키의 ON DELETE CASCADE로 함께 지워집니다.
            'DELETE FROM posts WHERE deleted_at < NOW() - INTERVAL :days DAY
             AND NOT EXISTS (SELECT 1 FROM comments c WHERE c.post_id = posts.id)
             AND NOT EXISTS (SELECT 1 FROM attachments a WHERE a.post_id = posts.id)',
        ];
        $deleted = [];
        foreach ($queries as $query) {
            $statement = $this->pdo->prepare($query);
            $statement->bindValue(':days', $days, PDO::PARAM_INT);
            $statement->execute();
            $deleted[] = $statement->rowCount();
        }
        return $deleted[1] + $deleted[2];
    }

    /**
     * 글과 그 글의 댓글을 한 트랜잭션에서 삭제합니다.
     */
    public function delete(int $id): void
    {
        $this->queryBuilder()->transaction(function (QueryBuilder $qb) use ($id): void {
            $now = date('Y-m-d H:i:s');
            $qb->table('posts')->update(['deleted_at' => $now])
                ->where('id', '=', $id)->where('deleted_at', '=', null)->exec();
            $qb->table('comments')->update(['deleted_at' => $now])
                ->where('post_id', '=', $id)->where('deleted_at', '=', null)->exec();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function comments(int $postId): array
    {
        return $this->queryBuilder()->table('comments c')
            ->select('c.id', 'c.user_id', 'c.body', 'c.created_at', 'u.display_name AS author', 'u.login_id AS author_login_id')
            ->join('users u', 'INNER', 'u.id', '=', 'c.user_id')
            ->where('c.post_id', '=', $postId)
            ->where('c.deleted_at', '=', null)
            ->orderBy('c.id')
            ->exec();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findComment(int $id): ?array
    {
        $rows = $this->queryBuilder()->table('comments')
            ->select('id', 'post_id', 'user_id', 'body')
            ->where('id', '=', $id)
            ->where('deleted_at', '=', null)
            ->exec();
        return $rows[0] ?? null;
    }

    /**
     * 댓글을 추가합니다. 글이 없거나 삭제되었으면 null입니다.
     *
     * 글 행을 FOR UPDATE로 잠가, 글 삭제와 동시에 들어온 댓글이 남지 않게 합니다.
     */
    public function addComment(int $postId, int $userId, string $body): ?int
    {
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT id FROM posts WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
            $lock->bindValue(':id', $postId, PDO::PARAM_INT);
            $lock->execute();
            if ($lock->fetch() === false) {
                $this->pdo->rollBack();
                return null;
            }
            $insert = $this->pdo->prepare('INSERT INTO comments (post_id, user_id, body) VALUES (:post_id, :user_id, :body)');
            $insert->execute([':post_id' => $postId, ':user_id' => $userId, ':body' => $body]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function deleteComment(int $id): void
    {
        $this->queryBuilder()->table('comments')
            ->update(['deleted_at' => date('Y-m-d H:i:s')])
            ->where('id', '=', $id)
            ->where('deleted_at', '=', null)
            ->exec();
    }
}
