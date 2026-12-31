<?php

namespace Model\Board;

use Controller\UploadedFile;

/**
 * 첨부 파일의 검사와 저장.
 *
 * 파일은 웹 루트 밖의 APP.UPLOAD_DIR(기본 storage/uploads)에 무작위 이름과 확장자 없이 저장합니다.
 * 주소로 직접 열거나 실행할 수 없고, AttachmentController를 거쳐야만 내려받을 수 있습니다.
 */
final class AttachmentStorage
{
    public const MAX_FILES = 5;
    public const MAX_BYTES = 5 * 1024 * 1024;
    /** 화면에 바로 보여 주는 형식입니다. 내용까지 확인합니다. */
    private const IMAGES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    /** 항상 내려받기로만 보냅니다. */
    private const DOWNLOADS = ['pdf', 'txt', 'csv', 'zip', 'docx', 'xlsx', 'pptx', 'hwp', 'hwpx'];

    private readonly string $directory;

    public function __construct(array $environments)
    {
        $directory = (string) ($environments['APP']['UPLOAD_DIR'] ?? 'storage/uploads');
        $this->directory = preg_match('#^([A-Za-z]:)?[\\\\/]#', $directory) ? $directory : dirname(__DIR__, 2) . '/' . $directory;
    }

    /** 파일 선택 창에 넣을 accept 값입니다. */
    public static function accept(): string
    {
        return '.' . implode(',.', [...array_keys(self::IMAGES), ...self::DOWNLOADS]);
    }

    public static function isImage(string $mime): bool
    {
        return in_array($mime, self::IMAGES, true);
    }

    /**
     * @param list<UploadedFile> $files
     * @param int $existing 글에 이미 있고 지우지 않을 파일 수
     */
    public static function error(array $files, int $existing = 0): ?string
    {
        if (count($files) + $existing > self::MAX_FILES) {
            return '파일은 글마다 ' . self::MAX_FILES . '개까지 첨부할 수 있습니다.';
        }
        $maxBytes = UploadedFile::maxBytes(self::MAX_BYTES);
        foreach ($files as $file) {
            $name = "'{$file->clientName}'";
            if (in_array($file->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->size > $maxBytes) {
                return "{$name} 파일이 너무 큽니다. 파일 하나는 " . self::formatSize($maxBytes) . '까지 첨부할 수 있습니다.';
            }
            if ($file->error !== UPLOAD_ERR_OK) {
                return "{$name} 파일을 받지 못했습니다. 다시 시도하세요.";
            }
            if ($file->size === 0) {
                return "{$name}은(는) 빈 파일입니다.";
            }
            $image = self::IMAGES[$file->extension()] ?? null;
            if ($image === null && !in_array($file->extension(), self::DOWNLOADS, true)) {
                return "{$name}은(는) 첨부할 수 없는 형식입니다.";
            }
            if ($image !== null && ($file->detectedType() !== $image || @getimagesize($file->path) === false)) {
                return "{$name}의 내용이 확장자와 다릅니다.";
            }
            if ($image !== null && ImageMetadata::strip($file->contents(), $image) === null) {
                return "{$name}은(는) 손상된 이미지입니다. 다른 이름으로 다시 저장한 뒤 첨부하세요.";
            }
        }
        return null;
    }

    /**
     * 이미지는 촬영 위치 같은 메타데이터를 지우고 저장합니다. 다른 형식은 받은 그대로 둡니다.
     *
     * @return array{stored_name: string, original_name: string, mime: string, size: int}
     */
    public function store(UploadedFile $file): array
    {
        $name = bin2hex(random_bytes(16));
        $path = $this->path($name);
        // 동시에 같은 폴더를 만들면 한쪽의 mkdir은 실패하므로 결과는 is_dir로 확인합니다.
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0750, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('Unable to create APP.UPLOAD_DIR.');
        }
        $image = self::IMAGES[$file->extension()] ?? null;
        $size = $file->size;
        if ($image === null) {
            $file->moveTo($path);
        } else {
            $contents = ImageMetadata::strip($file->contents(), $image) ?? throw new \RuntimeException('Malformed image.');
            $size = strlen($contents);
            if (file_put_contents($path, $contents) !== $size) {
                @unlink($path);
                throw new \RuntimeException('Unable to store the uploaded file.');
            }
        }
        return [
            'stored_name' => $name,
            'original_name' => $file->clientName,
            'mime' => $image ?? 'application/octet-stream',
            'size' => $size,
        ];
    }

    public function path(string $storedName): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $storedName)) {
            throw new \InvalidArgumentException('Invalid stored file name.');
        }
        return $this->directory . '/' . substr($storedName, 0, 2) . '/' . $storedName;
    }

    /** 이미 없는 파일은 넘어갑니다. 지우지 못하면 로그만 남기고 요청은 계속합니다. */
    public function delete(string $storedName): void
    {
        $path = $this->path($storedName);
        if (is_file($path) && !@unlink($path)) {
            error_log('Unable to delete attachment ' . $storedName);
        }
    }

    public static function formatSize(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? rtrim(rtrim(number_format($bytes / 1024 / 1024, 1), '0'), '.') . 'MB'
            : max(1, (int) round($bytes / 1024)) . 'KB';
    }
}
