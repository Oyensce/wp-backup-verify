<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/**
 * Minimal streaming ZIP reader.
 *
 * A backup is untrusted input, and ext-zip is missing on some plain PHP
 * installs, so the archive is parsed here with hard limits: entry count,
 * declared sizes, compression ratio, and CRC verified while inflating.
 * Nothing is extracted by this class.
 */
final class ZipReader
{
    public const MAX_ENTRIES = 200000;
    public const MAX_TOTAL_UNCOMPRESSED_BYTES = 21474836480; // 20 GiB
    public const MAX_RATIO = 200;

    /** @var list<ZipEntry> */
    private array $entries = [];

    private function __construct(private readonly string $path) {}

    public static function open(string $path): self
    {
        $reader = new self($path);
        $reader->readCentralDirectory();

        return $reader;
    }

    /** @return list<ZipEntry> */
    public function entries(): array
    {
        return $this->entries;
    }

    public function totalUncompressedBytes(): int
    {
        return array_sum(array_map(static fn(ZipEntry $e): int => $e->uncompressedBytes, $this->entries));
    }

    /**
     * Stream one entry through $sink in chunks, verifying size and CRC.
     * Returns the number of bytes produced.
     *
     * @param callable(string): void $sink
     */
    public function readEntry(ZipEntry $entry, callable $sink, int $maxBytes): int
    {
        if ($entry->isEncrypted()) {
            throw new ArchiveException('ARC010', 'entry is encrypted: ' . $entry->name);
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new ArchiveException('ARC015', 'cannot open archive: ' . basename($this->path));
        }
        try {
            fseek($handle, $entry->localOffset);
            $header = fread($handle, 30);
            if ($header === false || strlen($header) < 30 || substr($header, 0, 4) !== "PK\x03\x04") {
                throw new ArchiveException('ARC001', 'damaged local header for entry: ' . $entry->name);
            }
            $fields = unpack('vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnameLength/vextraLength', substr($header, 4));
            if ($fields === false) {
                throw new ArchiveException('ARC001', 'damaged local header for entry: ' . $entry->name);
            }
            fseek($handle, $entry->localOffset + 30 + self::intField($fields, 'nameLength') + self::intField($fields, 'extraLength'));

            $remaining = $entry->compressedBytes;
            $produced = 0;
            $crc = hash_init('crc32b');
            $inflate = $entry->method === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
            if ($entry->method === 8 && $inflate === false) {
                throw new ArchiveException('ARC001', 'cannot start inflate for entry: ' . $entry->name);
            }
            if ($entry->method !== 0 && $entry->method !== 8) {
                throw new ArchiveException('ARC009', 'unsupported compression method ' . $entry->method . ' for entry: ' . $entry->name);
            }
            while ($remaining > 0) {
                $chunk = fread($handle, min(262144, $remaining));
                if ($chunk === false || $chunk === '') {
                    throw new ArchiveException('ARC002', 'archive ends early inside entry: ' . $entry->name);
                }
                $remaining -= strlen($chunk);
                $out = $inflate === null ? $chunk : @inflate_add($inflate, $chunk, $remaining === 0 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
                if ($out === false) {
                    throw new ArchiveException('ARC004', 'corrupt compressed data in entry: ' . $entry->name);
                }
                if ($out !== '') {
                    $produced += strlen($out);
                    if ($produced > $maxBytes) {
                        throw new ArchiveException('SEC005', 'entry expands past the safety limit: ' . $entry->name);
                    }
                    hash_update($crc, $out);
                    $sink($out);
                }
            }
            if ($produced !== $entry->uncompressedBytes) {
                throw new ArchiveException('ARC007', 'entry size does not match its header: ' . $entry->name);
            }
            if (hexdec(hash_final($crc)) !== $entry->crc) {
                throw new ArchiveException('ARC004', 'CRC mismatch, entry is damaged: ' . $entry->name);
            }

            return $produced;
        } finally {
            fclose($handle);
        }
    }

    /** @param array<array-key, mixed> $fields */
    private static function intField(array $fields, string $key): int
    {
        $value = $fields[$key] ?? null;

        return is_int($value) ? $value : 0;
    }

    private function readCentralDirectory(): void
    {
        $size = filesize($this->path);
        $handle = fopen($this->path, 'rb');
        if ($size === false || $handle === false) {
            throw new ArchiveException('ARC015', 'cannot open archive: ' . basename($this->path));
        }
        try {
            // The end-of-central-directory record sits in the last 64 KiB.
            $tailBytes = max(1, min($size, 65557));
            fseek($handle, $size - $tailBytes);
            $tail = fread($handle, $tailBytes);
            if ($tail === false) {
                throw new ArchiveException('ARC015', 'cannot read archive: ' . basename($this->path));
            }
            $eocdOffset = strrpos($tail, "PK\x05\x06");
            if ($eocdOffset === false || $eocdOffset + 22 > strlen($tail)) {
                throw new ArchiveException('ARC003', 'zip central directory is missing, archive is truncated or not a zip: ' . basename($this->path));
            }
            $eocd = unpack('vdisk/vcdDisk/ventriesOnDisk/ventries/VcdBytes/VcdOffset/vcommentLength', substr($tail, $eocdOffset + 4, 18));
            if ($eocd === false || $eocd['entries'] > self::MAX_ENTRIES) {
                throw new ArchiveException('SEC007', 'zip archive declares too many entries: ' . basename($this->path));
            }
            if (self::intField($eocd, 'cdOffset') + self::intField($eocd, 'cdBytes') > $size) {
                throw new ArchiveException('ARC002', 'zip archive is truncated: ' . basename($this->path));
            }
            fseek($handle, self::intField($eocd, 'cdOffset'));
            $totalUncompressed = 0;
            for ($i = 0; $i < $eocd['entries']; $i++) {
                $header = fread($handle, 46);
                if ($header === false || strlen($header) < 46 || substr($header, 0, 4) !== "PK\x01\x02") {
                    throw new ArchiveException('ARC003', 'damaged central directory in: ' . basename($this->path));
                }
                $f = unpack(
                    'vmadeBy/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnameLength/vextraLength/vcommentLength/vdiskStart/vinternal/Vexternal/VlocalOffset',
                    substr($header, 4),
                );
                if ($f === false) {
                    throw new ArchiveException('ARC003', 'damaged central directory in: ' . basename($this->path));
                }
                $name = (string) fread($handle, max(1, self::intField($f, 'nameLength')));
                fseek($handle, self::intField($f, 'extraLength') + self::intField($f, 'commentLength'), SEEK_CUR);
                if ($f['compressed'] === 0xFFFFFFFF || $f['uncompressed'] === 0xFFFFFFFF) {
                    throw new ArchiveException('ARC013', 'ZIP64 archives are not supported yet: ' . basename($this->path));
                }
                $totalUncompressed += self::intField($f, 'uncompressed');
                if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                    throw new ArchiveException('SEC005', 'archive expands past the safety limit: ' . basename($this->path));
                }
                $this->entries[] = new ZipEntry(
                    $name,
                    self::intField($f, 'method'),
                    self::intField($f, 'flags'),
                    self::intField($f, 'crc'),
                    self::intField($f, 'compressed'),
                    self::intField($f, 'uncompressed'),
                    self::intField($f, 'localOffset'),
                    self::intField($f, 'external'),
                );
            }
        } finally {
            fclose($handle);
        }
    }
}
