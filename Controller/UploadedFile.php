<?php

namespace Controller;

/**
 * multipart 폼으로 받은 파일 하나.
 *
 * 브라우저가 보낸 이름과 형식은 믿을 수 없습니다. 저장할 이름은 새로 만들고,
 * 형식이 중요하면 detectedType()으로 내용을 확인하세요.
 */
final class UploadedFile
{
    private function __construct(
        public readonly string $clientName,
        public readonly string $path,
        public readonly int $size,
        public readonly int $error,
    ) {
    }

    /**
     * 파일을 고르지 않은 입력은 빼고 반환합니다. name="files[]"와 name="file"을 모두 처리합니다.
     *
     * @return list<self>
     */
    public static function all(string $key): array
    {
        $input = $_FILES[$key] ?? null;
        if ($input === null) {
            return [];
        }
        $files = [];
        foreach ((array) $input['error'] as $index => $error) {
            $value = static fn (string $field): mixed => is_array($input[$field]) ? ($input[$field][$index] ?? null) : $input[$field];
            if (!is_int($error) || !is_string($value('name')) || !is_string($value('tmp_name'))) {
                throw new HttpException('파일 입력의 형식이 올바르지 않습니다.');
            }
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $files[] = new self(self::cleanName($value('name')), $value('tmp_name'), (int) $value('size'), $error);
        }
        return $files;
    }

    /** PHP 설정(upload_max_filesize)까지 고려해 실제로 받을 수 있는 최대 크기입니다. */
    public static function maxBytes(int $limit): int
    {
        $ini = self::iniBytes('upload_max_filesize');
        return $ini > 0 ? min($limit, $ini) : $limit;
    }

    /** "8M" 같은 PHP 설정값을 바이트로 바꿉니다. 0은 제한 없음입니다. */
    public static function iniBytes(string $setting): int
    {
        $value = trim((string) ini_get($setting));
        $unit = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower(substr($value, -1))] ?? 1;
        return (int) $value * $unit;
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->clientName, PATHINFO_EXTENSION));
    }

    /** 파일 내용으로 알아낸 MIME 형식입니다. */
    public function detectedType(): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($this->path);
    }

    public function contents(): string
    {
        $contents = $this->error === UPLOAD_ERR_OK && is_uploaded_file($this->path) ? file_get_contents($this->path) : false;
        return $contents === false ? throw new \RuntimeException('Unable to read the uploaded file.') : $contents;
    }

    public function moveTo(string $target): void
    {
        if ($this->error !== UPLOAD_ERR_OK || !move_uploaded_file($this->path, $target)) {
            throw new \RuntimeException('Unable to store the uploaded file.');
        }
    }

    /** 경로와 제어 문자를 지우고, 확장자를 남기면서 150자로 줄입니다. */
    private static function cleanName(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : 'file';
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\p{C}"]+/u', '', $name));
        $extension = mb_substr(pathinfo($name, PATHINFO_EXTENSION), 0, 10);
        if (mb_strlen($name) > 150) {
            $name = mb_substr($name, 0, 149 - mb_strlen($extension)) . '.' . $extension;
        }
        return $name === '' ? 'file' : $name;
    }
}
