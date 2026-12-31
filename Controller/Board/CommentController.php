<?php

namespace Controller\Board;

use Controller\HttpException;
use Controller\Response;
use Model\Board\PostModel;
use Model\Board\RateLimiter;

class CommentController extends BoardController
{
    /** 회원마다 10분에 20개까지 쓸 수 있습니다. */
    private const LIMIT = 20;
    private const LIMIT_MINUTES = 10;

    /** POST /posts/{postId}/comments */
    public function store(): Response
    {
        $user = Auth::requireVerified();
        $post = $this->findPost($this->idParameter('postId'));

        $body = $this->text('body');
        $errors = PostModel::commentErrors($body);
        $status = 422;
        if ($errors === []
            && (new RateLimiter($this->environments))->attempt('comment-user', (string) $user['id'], self::LIMIT, self::LIMIT_MINUTES) === null) {
            $errors['body'] = '댓글을 너무 자주 썼습니다. ' . self::LIMIT_MINUTES . '분 뒤에 다시 시도하세요.';
            $status = 429;
        }
        if ($errors !== []) {
            return $this->page('show', $post['title'], [
                'post' => $post,
                'comments' => $this->posts()->comments((int) $post['id']),
                'attachments' => $this->posts()->attachments((int) $post['id']),
                'commentBody' => $body,
                'errors' => $errors,
            ], $status);
        }

        $id = $this->posts()->addComment((int) $post['id'], $user['id'], $body);
        if ($id === null) {
            // 화면을 연 뒤 다른 요청에서 글이 삭제된 경우입니다.
            throw new HttpException('요청한 글을 찾을 수 없습니다.', 404);
        }
        return $this->redirectWith('/posts/' . $post['id'] . '#comment-' . $id, '댓글을 등록했습니다.');
    }

    /** DELETE /comments/{commentId} */
    public function destroy(): Response
    {
        $id = $this->idParameter('commentId');
        $comment = $this->posts()->findComment($id)
            ?? throw new HttpException('요청한 댓글을 찾을 수 없습니다.', 404);
        Auth::requireDelete($comment);

        $this->posts()->deleteComment($id);
        return $this->redirectWith('/posts/' . $comment['post_id'] . '#comments', '댓글을 삭제했습니다.');
    }
}
