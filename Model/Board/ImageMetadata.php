<?php

namespace Model\Board;

/**
 * 이미지에서 촬영 위치, 기기 이름, 설명 같은 메타데이터를 지웁니다.
 *
 * 다시 압축하지 않고 파일 구조만 고치므로 화질이 그대로이고 GD나 Imagick이 필요 없습니다.
 * 휴대폰 사진이 옆으로 눕지 않도록 회전 방향만 새로 만든 EXIF에 남깁니다. 색상 프로필도 남깁니다.
 */
final class ImageMetadata
{
    /** 화면 표시에 필요한 PNG 보조 청크입니다. 대문자로 시작하는 필수 청크는 항상 남깁니다. */
    private const PNG_KEEP = [
        'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT',
    ];

    /** 메타데이터를 지운 파일 내용을 반환합니다. 구조를 읽을 수 없으면 null입니다. */
    public static function strip(string $data, string $mime): ?string
    {
        try {
            return match ($mime) {
                'image/jpeg' => self::jpeg($data),
                'image/png' => self::png($data),
                'image/webp' => self::webp($data),
                'image/gif' => self::gif($data),
                default => null,
            };
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    private static function jpeg(string $data): string
    {
        self::expect(str_starts_with($data, "\xFF\xD8"));
        $orientation = 1;
        $output = '';
        $offset = 2;
        $end = strlen($data);
        while (true) {
            self::expect(self::read($data, $offset, 1) === "\xFF");
            while (self::read($data, $offset, 1) === "\xFF") {
                $offset++;
            }
            $marker = ord($data[$offset++]);
            if ($marker === 0xD9) {
                break;
            }
            $length = self::integer('n', $data, $offset);
            self::expect($length >= 2);
            $payload = self::read($data, $offset + 2, $length - 2);
            $offset += $length;

            if ($marker === 0xE1 && str_starts_with($payload, "Exif\0")) {
                $orientation = self::orientation(substr($payload, 6));
            }
            // APP0(JFIF), 색상 프로필, APP14(Adobe 색 변환)만 남깁니다. FE는 주석입니다.
            $keep = $marker === 0xE0 || $marker === 0xEE || ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0"));
            if ($keep || (($marker < 0xE0 || $marker > 0xEF) && $marker !== 0xFE)) {
                $output .= "\xFF" . chr($marker) . pack('n', $length) . $payload;
            }
            if ($marker !== 0xDA) {
                continue;
            }

            // 압축된 그림 데이터는 다음 마커까지 그대로 복사합니다. FF00과 RST(D0~D7)는 데이터의 일부입니다.
            $next = preg_match('/\xFF+[^\x00\xD0-\xD7\xFF]/', $data, $match, PREG_OFFSET_CAPTURE, $offset) ? $match[0][1] : $end;
            $output .= substr($data, $offset, $next - $offset);
            $offset = $next;
            if ($next === $end) {
                break; // 끝 표시가 없는 파일도 브라우저는 보여 줍니다.
            }
        }
        // 끝 표시 뒤의 내용(움직이는 사진의 동영상 등)은 버립니다. 그 안에도 위치가 있을 수 있습니다.
        $exif = "Exif\0\0" . self::exif($orientation);
        $header = $orientation === 1 ? '' : "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
        return "\xFF\xD8" . $header . $output . "\xFF\xD9";
    }

    private static function png(string $data): string
    {
        $signature = "\x89PNG\r\n\x1A\n";
        self::expect(str_starts_with($data, $signature));
        $output = $signature;
        $offset = 8;
        do {
            $length = self::integer('N', $data, $offset);
            $chunk = self::read($data, $offset, $length + 12);
            $type = substr($chunk, 4, 4);
            $offset += $length + 12;
            if ($type === 'eXIf') {
                $orientation = self::orientation(substr($chunk, 8, $length));
                if ($orientation !== 1) {
                    $exif = self::exif($orientation);
                    $output .= pack('N', strlen($exif)) . 'eXIf' . $exif . pack('N', crc32('eXIf' . $exif));
                }
            } elseif (ctype_upper($type[0]) || in_array($type, self::PNG_KEEP, true)) {
                $output .= $chunk;
            }
        } while ($type !== 'IEND');
        return $output;
    }

    private static function webp(string $data): string
    {
        self::expect(str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP');
        $end = min(strlen($data), self::integer('V', $data, 4) + 8);
        $orientation = 1;
        $chunks = [];
        for ($offset = 12; $offset + 8 <= $end; $offset += 8 + $length + $length % 2) {
            $type = substr($data, $offset, 4);
            $length = self::integer('V', $data, $offset + 4);
            $payload = self::read($data, $offset + 8, $length);
            if ($type === 'EXIF') {
                $orientation = self::orientation(str_starts_with($payload, "Exif\0\0") ? substr($payload, 6) : $payload);
            } elseif (in_array($type, ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'], true)) {
                $chunks[] = [$type, $payload];
            }
        }
        self::expect($chunks !== []);
        if ($chunks[0][0] === 'VP8X') {
            // 확장 헤더의 EXIF(08)와 XMP(04) 표시를 실제 내용과 맞춥니다.
            $flags = ord(self::read($chunks[0][1], 0, 1)) & ~0x0C;
            if ($orientation !== 1) {
                $flags |= 0x08;
                $chunks[] = ['EXIF', self::exif($orientation)];
            }
            $chunks[0][1][0] = chr($flags);
        }
        $output = 'WEBP';
        foreach ($chunks as [$type, $payload]) {
            $output .= $type . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 === 1 ? "\0" : '');
        }
        return 'RIFF' . pack('V', strlen($output)) . $output;
    }

    private static function gif(string $data): string
    {
        self::expect(in_array(substr($data, 0, 6), ['GIF87a', 'GIF89a'], true));
        $palette = static fn (int $flags): int => $flags & 0x80 ? 3 * 2 ** (($flags & 7) + 1) : 0;
        $offset = 13 + $palette(ord(self::read($data, 10, 1)));
        $output = self::read($data, 0, $offset);
        while (($type = self::read($data, $offset, 1)) !== ';') {
            $start = $offset;
            $keep = true;
            if ($type === ',') {
                $offset += 11 + $palette(ord(self::read($data, $offset + 9, 1)));
            } else {
                self::expect($type === '!');
                $label = ord(self::read($data, $offset + 1, 1));
                // FE는 주석입니다. 응용 프로그램 확장(FF)은 반복 재생 설정만 남깁니다.
                $keep = $label !== 0xFE
                    && ($label !== 0xFF || in_array(substr($data, $offset + 3, 11), ['NETSCAPE2.0', 'ANIMEXTS1.0'], true));
                $offset += 2;
            }
            while (($size = ord(self::read($data, $offset, 1))) !== 0) {
                $offset += $size + 1;
            }
            $offset++;
            if ($keep) {
                $output .= substr($data, $start, $offset - $start);
            }
        }
        return $output . ';';
    }

    /** EXIF(TIFF 구조)에서 회전 방향만 읽습니다. 없거나 깨졌으면 1(그대로)입니다. */
    private static function orientation(string $tiff): int
    {
        try {
            $little = self::read($tiff, 0, 2) === 'II';
            [$short, $long] = $little ? ['v', 'V'] : ['n', 'N'];
            $directory = self::integer($long, $tiff, 4);
            $count = self::integer($short, $tiff, $directory);
            for ($i = 0; $i < $count; $i++) {
                $entry = $directory + 2 + $i * 12;
                if (self::integer($short, $tiff, $entry) === 0x0112) {
                    $value = self::integer($short, $tiff, $entry + 8);
                    return $value >= 1 && $value <= 8 ? $value : 1;
                }
            }
        } catch (\UnexpectedValueException) {
            // 회전 정보만 잃을 뿐이므로 이미지는 그대로 받습니다.
        }
        return 1;
    }

    /** 회전 방향 하나만 든 EXIF를 만듭니다. */
    private static function exif(int $orientation): string
    {
        return "II*\0" . pack('VvvvVvvV', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
    }

    private static function integer(string $format, string $data, int $offset): int
    {
        return unpack($format, self::read($data, $offset, in_array($format, ['n', 'v'], true) ? 2 : 4))[1];
    }

    private static function read(string $data, int $offset, int $length): string
    {
        self::expect($offset >= 0 && $length >= 0 && $offset + $length <= strlen($data));
        return substr($data, $offset, $length);
    }

    private static function expect(bool $condition): void
    {
        if (!$condition) {
            throw new \UnexpectedValueException('Malformed image.');
        }
    }
}
