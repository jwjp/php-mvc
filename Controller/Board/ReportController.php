<?php

namespace Controller\Board;

use Controller\HttpException;
use Controller\Response;
use Model\Board\RateLimiter;
use Model\Board\ReportModel;
use Model\Board\Text;

/**
 * 회원의 신고와 관리자의 처리.
 */
class ReportController extends BoardController
{
    /** 회원마다 1시간에 10번까지 신고할 수 있습니다. */
    private const LIMIT = 10;
    private const LIMIT_MINUTES = 60;

    /** GET /posts/{postId}/report?comment= */
    public function create(): Response
    {
        [, $post, $comment] = $this->target();
        return $this->page('report', '신고', ['post' => $post, 'comment' => $comment, 'reason' => '']);
    }

    /** POST /posts/{postId}/report */
    public function store(): Response
    {
        [$user, $post, $comment] = $this->target();
        $reason = $this->text('reason');
        $status = 422;
        $error = Text::check($reason, '신고 이유', ReportModel::REASON_MAX);
        if ($error === null
            && (new RateLimiter($this->environments))->attempt('report-user', (string) $user['id'], self::LIMIT, self::LIMIT_MINUTES) === null) {
            $error = '신고가 너무 많습니다. ' . self::LIMIT_MINUTES . '분 뒤에 다시 시도하세요.';
            $status = 429;
        }
        if ($error !== null) {
            return $this->page('report', '신고', [
                'post' => $post, 'comment' => $comment, 'reason' => $reason, 'errors' => ['reason' => $error],
            ], $status);
        }
        $added = $this->reports()->add($user['id'], (int) $post['id'], (int) ($comment['id'] ?? 0), $reason);
        return $this->redirectWith('/posts/' . $post['id'], $added ? '신고했습니다. 관리자가 확인합니다.' : '이미 신고했습니다.');
    }

    /** GET /admin/reports */
    public function index(): Response
    {
        Auth::requireAdmin();
        return $this->page('reports', '신고', ['reports' => $this->reports()->open()]);
    }

    /** PUT /admin/reports/{reportId} */
    public function resolve(): Response
    {
        Auth::requireAdmin();
        $resolved = $this->reports()->resolve($this->idParameter('reportId'));
        return $this->redirectWith('/admin/reports', $resolved ? '처리한 신고로 표시했습니다.' : '이미 처리한 신고입니다.');
    }

    /**
     * 신고할 수 있는 회원과 대상인지 확인합니다.
     *
     * @return array{array, array, array|null} 회원, 글, 댓글(글을 신고하면 null)
     */
    private function target(): array
    {
        $user = Auth::requireVerified();
        $post = $this->findPost($this->idParameter('postId'));
        $comment = null;
        if (isset($this->variables['comment'])) {
            $id = Text::id($this->variables['comment']);
            $comment = $id === null ? null : $this->posts()->findComment($id);
            if ($comment === null || (int) $comment['post_id'] !== (int) $post['id']) {
                throw new HttpException('요청한 댓글을 찾을 수 없습니다.', 404);
            }
        }
        if ((int) ($comment ?? $post)['user_id'] === $user['id']) {
            throw new HttpException('내가 쓴 글과 댓글은 신고할 수 없습니다.', 409);
        }
        return [$user, $post, $comment];
    }
}
