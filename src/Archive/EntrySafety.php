<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/** Checks one archive entry name and attributes before anything trusts it. */
final class EntrySafety
{
    public const MAX_DEPTH = 32;

    /** @return array{ruleId: string, detail: string}|null */
    public static function problem(ZipEntry $entry): ?array
    {
        $name = str_replace('\\', '/', $entry->name);
        if ($name === '' || str_contains($name, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return ['ruleId' => 'SEC009', 'detail' => 'entry name contains control characters'];
        }
        if (preg_match('//u', $name) !== 1) {
            return ['ruleId' => 'ARC012', 'detail' => 'entry name is not valid UTF-8'];
        }
        if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:/#', $name) === 1) {
            return ['ruleId' => 'SEC002', 'detail' => 'absolute path entry: ' . $name];
        }
        $segments = explode('/', trim($name, '/'));
        foreach ($segments as $segment) {
            if ($segment === '..') {
                return ['ruleId' => 'SEC001', 'detail' => 'path traversal entry: ' . $name];
            }
        }
        if (count($segments) > self::MAX_DEPTH) {
            return ['ruleId' => 'SEC008', 'detail' => 'entry nesting deeper than ' . self::MAX_DEPTH . ': ' . $name];
        }
        // Unix file type lives in the high 16 bits of external attributes.
        $fileType = ($entry->externalAttributes >> 16) & 0xF000;
        if ($fileType === 0xA000) {
            return ['ruleId' => 'SEC003', 'detail' => 'symlink entry: ' . $name];
        }
        if ($entry->compressedBytes > 0
            && $entry->uncompressedBytes / $entry->compressedBytes > ZipReader::MAX_RATIO
            && $entry->uncompressedBytes > 10485760) {
            return ['ruleId' => 'SEC006', 'detail' => 'suspicious compression ratio (possible zip bomb): ' . $name];
        }

        return null;
    }
}
