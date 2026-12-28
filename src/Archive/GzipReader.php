<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/**
 * Streaming gzip reader that verifies the trailer (CRC32 and original
 * size) itself, because a truncated stream can otherwise look like a
 * clean end. Content goes to a sink in chunks; memory stays bounded.
 */
final class GzipReader
{
    /**
     * @param callable(string): void $sink
     * @return int uncompressed bytes produced
     */
    public static function stream(string $path, callable $sink, int $maxBytes = 21474836480): int
    {
        $size = filesize($path);
        $handle = fopen($path, 'rb');
        if ($size === false || $handle === false) {
            throw new ArchiveException('ARC015', 'cannot open gzip file: ' . basename($path));
        }
        try {
            if ($size < 18) {
                throw new ArchiveException('ARC002', 'gzip file is truncated: ' . basename($path));
            }
            $header = (string) fread($handle, 10);
            if (strlen($header) < 10 || $header[0] !== "\x1f" || $header[1] !== "\x8b" || $header[2] !== "\x08") {
                throw new ArchiveException('ARC014', 'file does not start with a gzip header: ' . basename($path));
            }
            $flags = ord($header[3]);
            if (($flags & 0x04) !== 0) { // FEXTRA
                $extraLength = unpack('v', (string) fread($handle, 2));
                fseek($handle, self::intField($extraLength, 1), SEEK_CUR);
            }
            if (($flags & 0x08) !== 0) { // FNAME
                self::skipZeroTerminated($handle);
            }
            if (($flags & 0x10) !== 0) { // FCOMMENT
                self::skipZeroTerminated($handle);
            }
            if (($flags & 0x02) !== 0) { // FHCRC
                fseek($handle, 2, SEEK_CUR);
            }
            $dataStart = (int) ftell($handle);
            $dataBytes = $size - $dataStart - 8;
            if ($dataBytes < 0) {
                throw new ArchiveException('ARC002', 'gzip file is truncated: ' . basename($path));
            }
            $inflate = inflate_init(ZLIB_ENCODING_RAW);
            if ($inflate === false) {
                throw new ArchiveException('ARC001', 'cannot start inflate for: ' . basename($path));
            }
            $crc = hash_init('crc32b');
            $produced = 0;
            $remaining = $dataBytes;
            while ($remaining > 0) {
                $chunk = fread($handle, min(262144, $remaining));
                if ($chunk === false || $chunk === '') {
                    throw new ArchiveException('ARC002', 'gzip stream ends early: ' . basename($path));
                }
                $remaining -= strlen($chunk);
                $out = @inflate_add($inflate, $chunk, $remaining === 0 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
                if ($out === false) {
                    throw new ArchiveException('ARC004', 'corrupt compressed data in: ' . basename($path));
                }
                if ($out !== '') {
                    $produced += strlen($out);
                    if ($produced > $maxBytes) {
                        throw new ArchiveException('SEC005', 'gzip expands past the safety limit: ' . basename($path));
                    }
                    hash_update($crc, $out);
                    $sink($out);
                }
            }
            $trailer = (string) fread($handle, 8);
            $fields = strlen($trailer) === 8 ? unpack('Vcrc/Visize', $trailer) : false;
            if ($fields === false
                || self::intField($fields, 'crc') !== (int) hexdec(hash_final($crc))
                || self::intField($fields, 'isize') !== $produced % 4294967296) {
                throw new ArchiveException('ARC005', 'gzip trailer does not match the data: ' . basename($path));
            }

            return $produced;
        } finally {
            fclose($handle);
        }
    }

    /** @param array<array-key, mixed>|false $fields */
    private static function intField(array|false $fields, string|int $key): int
    {
        $value = is_array($fields) ? ($fields[$key] ?? null) : null;

        return is_int($value) ? $value : 0;
    }

    /** @param resource $handle */
    private static function skipZeroTerminated(mixed $handle): void
    {
        while (true) {
            $byte = fread($handle, 1);
            if ($byte === false || $byte === '' || $byte === "\0") {
                return;
            }
        }
    }
}
