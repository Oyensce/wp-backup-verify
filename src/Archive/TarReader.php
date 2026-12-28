<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/**
 * Streaming tar reader: verifies header checksums and detects truncation
 * and link entries. Nothing is extracted.
 */
final class TarReader
{
    /**
     * @return list<array{name: string, size: int, type: string, link: string}>
     */
    public static function entries(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ArchiveException('ARC015', 'cannot open tar file: ' . basename($path));
        }
        $entries = [];
        try {
            while (true) {
                $header = fread($handle, 512);
                if ($header === false || $header === '') {
                    if ($entries === []) {
                        throw new ArchiveException('ARC006', 'tar archive is empty or truncated: ' . basename($path));
                    }
                    break;
                }
                if (strlen($header) < 512) {
                    throw new ArchiveException('ARC006', 'tar archive is truncated in a header: ' . basename($path));
                }
                if (trim($header, "\0") === '') {
                    break; // end-of-archive blocks
                }
                $storedChecksum = octdec(trim(substr($header, 148, 8), " \0"));
                $computed = 0;
                for ($i = 0; $i < 512; $i++) {
                    $computed += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
                }
                if ($computed !== $storedChecksum) {
                    throw new ArchiveException('ARC001', 'tar header checksum mismatch in: ' . basename($path));
                }
                $name = trim(substr($header, 0, 100), "\0");
                $prefix = trim(substr($header, 345, 155), "\0");
                if ($prefix !== '') {
                    $name = $prefix . '/' . $name;
                }
                $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
                $type = $header[156];
                $link = trim(substr($header, 157, 100), "\0");
                $entries[] = ['name' => $name, 'size' => $size, 'type' => $type, 'link' => $link];
                if (count($entries) > ZipReader::MAX_ENTRIES) {
                    throw new ArchiveException('SEC007', 'tar archive declares too many entries: ' . basename($path));
                }
                $padded = intdiv($size + 511, 512) * 512;
                if ($padded > 0 && fseek($handle, $padded, SEEK_CUR) !== 0) {
                    throw new ArchiveException('ARC006', 'tar archive is truncated in entry data: ' . basename($path));
                }
                if ($padded > 0 && feof($handle)) {
                    // Seeking past the end is allowed; prove the bytes exist.
                    $position = ftell($handle);
                    $fileSize = filesize($path);
                    if ($position === false || $fileSize === false || $position > $fileSize) {
                        throw new ArchiveException('ARC006', 'tar archive is truncated in entry data: ' . basename($path));
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }
}
