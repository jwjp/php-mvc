<?php

namespace Controller\Board;

use Controller\HttpException;
use Controller\Response;
use Controller\UploadedFile;
use Model\Board\AttachmentStorage;
use Model\Board\PostModel;
use Model\Board\Text;

class PostController extends BoardController
{
    private const PER_PAGE = 10;

    /** GET / */
    public function index(): Response
    {
        $page = filter_var($this->variables['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($page === false) {
            throw new HttpException('페이지 번호가 올바르지 않습니다.', 400);
        }
        $query = mb_substr(trim(mb_scrub($this->text('q'), 'UTF-8')), 0, 50);
        $result = $this->posts()->page($page, self::PER_PAGE, $query);

        return $this->page('index', '게시판', [
            'posts' => $result['items'],
            'page' => $page,
            'lastPage' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'total' => $result['total'],
            'query' => $query,
        ]);
    }

    /** GET /posts/{postId} */
    public function show(): Response
    {
        $post = $this->findPost($this->idParameter('postId'));
        return $this->page('show', $post['title'], [
            'post' => $post,
            'comments' => $this->posts()->comments((int) $post['id']),
            'attachments' => $this->posts()->attachments((int) $post['id']),
            'commentBody' => '',
        ]);
    }

    /** GET /posts/new */
    public function create(): Response
    {
        Auth::requireVerified();
        return $this->form('새 글', null, ['title' => '', 'body' => '']);
    }

    /** POST /posts */
    public function store(): Response
    {
        $user = Auth::requireVerified();
        $title = $this->text('title');
        $body = $this->text('body');
        $files = UploadedFile::all('files');
        $errors = $this->errors($title, $body, $files);
        if ($errors !== []) {
            return $this->form('새 글', null, ['title' => $title, 'body' => $body], [], $errors, 422);
        }

        $id = $this->withStoredFiles($files, fn (array $stored): int => $this->posts()->create($user['id'], $title, $body, $stored));
        return $this->redirectWith('/posts/' . $id, '글을 등록했습니다.');
    }

    /** GET /posts/{postId}/edit */
    public function edit(): Response
    {
        $post = $this->findPost($this->idParameter('postId'));
        Auth::requireOwner($post);
        return $this->form('글 수정', $post, $post, $this->posts()->attachments((int) $post['id']));
    }

    /** PUT /posts/{postId} */
    public function update(): Response
    {
        $post = $this->findPost($this->idParameter('postId'));
        Auth::requireOwner($post);

        $title = $this->text('title');
        $body = $this->text('body');
        $files = UploadedFile::all('files');
        $attachments = $this->posts()->attachments((int) $post['id']);
        // 이 글의 첨부 파일만 뺄 수 있습니다.
        $requested = array_map(Text::id(...), array_values((array) ($this->variables['removeFiles'] ?? [])));
        $removed = array_values(array_filter($attachments, static fn (array $item): bool => in_array((int) $item['id'], $requested, true)));

        $errors = $this->errors($title, $body, $files, count($attachments) - count($removed));
        if ($errors !== []) {
            return $this->form('글 수정', $post, ['title' => $title, 'body' => $body], $attachments, $errors, 422);
        }

        $removedIds = array_map(static fn (array $item): int => (int) $item['id'], $removed);
        $this->withStoredFiles($files, function (array $stored) use ($post, $title, $body, $removedIds): void {
            $this->posts()->update((int) $post['id'], $title, $body, $stored, $removedIds);
        });
        // DB에서 뺀 것이 확정된 뒤 파일을 지웁니다.
        $storage = new AttachmentStorage($this->environments);
        foreach ($removed as $item) {
            $storage->delete($item['stored_name']);
        }
        return $this->redirectWith('/posts/' . $post['id'], '글을 수정했습니다.');
    }

    private function form(string $title, ?array $post, array $values, array $attachments = [], array $errors = [], int $status = 200): Response
    {
        return $this->page('form', $title, [
            'post' => $post,
            'values' => $values,
            'attachments' => $attachments,
            'accept' => AttachmentStorage::accept(),
            'fileHint' => '이미지, PDF, 문서, 압축 파일을 ' . AttachmentStorage::MAX_FILES . '개까지, 하나에 '
                . AttachmentStorage::formatSize(UploadedFile::maxBytes(AttachmentStorage::MAX_BYTES)) . '까지 첨부할 수 있습니다.',
            'errors' => $errors,
        ], $status);
    }

    /**
     * @param list<UploadedFile> $files
     * @return array<string, string>
     */
    private function errors(string &$title, string &$body, array $files, int $existingFiles = 0): array
    {
        $errors = PostModel::postErrors($title, $body);
        if (($message = AttachmentStorage::error($files, $existingFiles)) !== null) {
            $errors['files'] = $message;
        }
        return $errors;
    }

    /**
     * 파일을 저장한 뒤 DB 작업을 실행합니다. 어느 쪽이든 실패하면 저장한 파일을 지웁니다.
     *
     * @param list<UploadedFile> $files
     */
    private function withStoredFiles(array $files, callable $save): mixed
    {
        $storage = new AttachmentStorage($this->environments);
        $stored = [];
        try {
            foreach ($files as $file) {
                $stored[] = $storage->store($file);
            }
            return $save($stored);
        } catch (\Throwable $exception) {
            foreach ($stored as $item) {
                $storage->delete($item['stored_name']);
            }
            throw $exception;
        }
    }

    /** DELETE /posts/{postId} */
    public function destroy(): Response
    {
        $post = $this->findPost($this->idParameter('postId'));
        Auth::requireDelete($post);
        $this->posts()->delete((int) $post['id']);
        return $this->redirectWith('/', '글을 삭제했습니다.');
    }
}
