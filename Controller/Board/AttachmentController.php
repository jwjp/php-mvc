<?php

namespace Controller\Board;

use Controller\HttpException;
use Controller\Response;
use Model\Board\AttachmentStorage;

class AttachmentController extends BoardController
{
    /** GET /attachments/{attachmentId} */
    public function show(): Response
    {
        $attachment = $this->posts()->findAttachment($this->idParameter('attachmentId'));
        $path = $attachment === null ? null : (new AttachmentStorage($this->environments))->path($attachment['stored_name']);
        if ($path === null || !is_file($path)) {
            throw new HttpException('요청한 파일을 찾을 수 없습니다.', 404);
        }
        // 이미지만 화면에 바로 보여 주고, 나머지는 브라우저가 열지 않도록 내려받게 합니다.
        return Response::file(
            $path,
            $attachment['mime'],
            $attachment['original_name'],
            AttachmentStorage::isImage($attachment['mime'])
        );
    }
}
