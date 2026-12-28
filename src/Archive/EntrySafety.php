<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/** Checks one archive entry name and attributes before anything trusts it. */
final class EntrySafety
{
    /** Returns a problem description, or null when the entry looks safe. */
    public static function problem(ZipEntry $entry): ?string
    {
        $name = str_replace('\\', '/', $entry->name);
        if ($name === '' || str_contains($name, "\0")) {
            return 'empty or invalid entry name';
        }
        if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:/#', $name) === 1) {
            return 'absolute path entry: ' . $name;
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return 'path traversal entry: ' . $name;
            }
        }
        // Unix file type lives in the high 16 bits of external attributes.
        $fileType = ($entry->externalAttributes >> 16) & 0xF000;
        if ($fileType === 0xA000) {
            return 'symlink entry: ' . $name;
        }
        if ($entry->compressedBytes > 0
            && $entry->uncompressedBytes / $entry->compressedBytes > ZipReader::MAX_RATIO
            && $entry->uncompressedBytes > 10485760) {
            return 'suspicious compression ratio (possible zip bomb): ' . $name;
        }

        return null;
    }
}
