<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Format;

use RuntimeException;

/**
 * Reads the All-in-One WP Migration .wpress container: sequential entries,
 * each a fixed 4377-byte header (name 255, size 14, mtime 12, prefix 4096,
 * null padded) followed by the raw file bytes, ending with an all-zero
 * 4377-byte block. Layout as documented in the plugin's own archiver
 * source. The archive is untrusted: sizes are bounded, entry names are
 * reported for safety checks, and no entry is ever executed or extracted.
 */
final class WpressReader
{
    public const HEADER_BYTES = 4377;
    private const MAX_ENTRIES = 200000;
    private const MAX_ENTRY_BYTES = 53687091200; // 50 GiB, above any real single file in a backup

    /**
     * @return array{entries: list<array{name: string, size: int, offset: int}>,
     *               problems: list<string>, eofMarker: bool}
     */
    public static function read(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot open ' . basename($path));
        }
        $fileSize = filesize($path);
        $entries = [];
        $problems = [];
        $eofMarker = false;
        try {
            while (true) {
                $offset = ftell($handle);
                $header = fread($handle, self::HEADER_BYTES);
                if ($header === false || $header === '') {
                    $problems[] = 'archive ends without the end-of-archive marker (truncated?)';
                    break;
                }
                if (strlen($header) < self::HEADER_BYTES) {
                    $problems[] = 'truncated entry header at byte ' . $offset;
                    break;
                }
                if (trim($header, "\0") === '') {
                    $eofMarker = true;
                    $rest = stream_get_contents($handle);
                    if ($rest !== false && trim($rest, "\0") !== '') {
                        $problems[] = 'unexpected data after the end-of-archive marker';
                    }
                    break;
                }
                $name = rtrim(substr($header, 0, 255), "\0");
                $sizeText = trim(rtrim(substr($header, 255, 14), "\0"));
                $prefix = rtrim(substr($header, 281, 4096), "\0");
                if ($name === '' || preg_match('/^\d+$/', $sizeText) !== 1) {
                    $problems[] = 'unreadable entry header at byte ' . $offset . ' (not a .wpress archive, or damaged)';
                    break;
                }
                $size = (int) $sizeText;
                if ($size > self::MAX_ENTRY_BYTES) {
                    $problems[] = 'entry ' . $name . ' claims an implausible size (' . $size . ' bytes)';
                    break;
                }
                $dataOffset = $offset + self::HEADER_BYTES;
                if ($fileSize !== false && $dataOffset + $size > $fileSize) {
                    $problems[] = 'entry ' . $name . ' is truncated: header claims ' . $size
                        . ' bytes but only ' . max(0, $fileSize - $dataOffset) . ' remain';
                    $entries[] = ['name' => $prefix === '' ? $name : $prefix . '/' . $name,
                        'size' => $size, 'offset' => $dataOffset];
                    break;
                }
                $entries[] = ['name' => $prefix === '' ? $name : $prefix . '/' . $name,
                    'size' => $size, 'offset' => $dataOffset];
                if (count($entries) > self::MAX_ENTRIES) {
                    $problems[] = 'more than ' . self::MAX_ENTRIES . ' entries; refusing to continue';
                    break;
                }
                if (fseek($handle, $dataOffset + $size) !== 0) {
                    $problems[] = 'cannot seek past entry ' . $name;
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['entries' => $entries, 'problems' => $problems, 'eofMarker' => $eofMarker];
    }

    /**
     * Stream one entry's bytes to a callback without loading it whole.
     *
     * @param callable(string): void $onChunk
     */
    public static function streamEntry(string $path, int $offset, int $size, callable $onChunk): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot open ' . basename($path));
        }
        try {
            fseek($handle, $offset);
            $remaining = $size;
            while ($remaining > 0) {
                $chunk = fread($handle, min(1048576, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $onChunk($chunk);
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }
    }
}
