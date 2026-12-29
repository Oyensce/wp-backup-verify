<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

/**
 * Minimal streaming ZIP reader, including ZIP64.
 *
 * A backup is untrusted input, and ext-zip is missing on some plain PHP
 * installs, so the archive is parsed here with hard limits: entry count,
 * declared sizes, compression ratio, and CRC verified while inflating.
 * ZIP64 extra fields and the ZIP64 end-of-central-directory record are
 * read, but the same limits apply: a ZIP64 value beyond them, a missing
 * or truncated ZIP64 field, or a multi-disk archive fails with ARC013
 * instead of being guessed at. Nothing is extracted by this class.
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
                $chunk = fread($handle, min(65536, $remaining));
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
    private static function intField(array $fields, string|int $key): int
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
            // A ZIP64 locator, when present, sits in the 20 bytes before it.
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
            if ($eocd === false) {
                throw new ArchiveException('ARC003', 'damaged end of central directory in: ' . basename($this->path));
            }
            $entries = self::intField($eocd, 'entries');
            $cdBytes = self::intField($eocd, 'cdBytes');
            $cdOffset = self::intField($eocd, 'cdOffset');
            $saturated = $entries === 0xFFFF || self::intField($eocd, 'entriesOnDisk') === 0xFFFF
                || $cdBytes === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF;
            $locatorAt = $eocdOffset - 20;
            $hasLocator = $locatorAt >= 0 && substr($tail, $locatorAt, 4) === "PK\x06\x07";
            if ($saturated && !$hasLocator) {
                throw new ArchiveException('ARC013', 'ZIP64 archive is missing its ZIP64 end of central directory: ' . basename($this->path));
            }
            if ($hasLocator) {
                [$entries, $cdBytes, $cdOffset] = $this->readZip64End($handle, $tail, $locatorAt, $size);
            } elseif (self::intField($eocd, 'disk') !== 0 || self::intField($eocd, 'cdDisk') !== 0) {
                throw new ArchiveException('ARC013', 'multi-disk zip archives are not supported: ' . basename($this->path));
            }
            if ($entries > self::MAX_ENTRIES) {
                throw new ArchiveException('SEC007', 'zip archive declares too many entries: ' . basename($this->path));
            }
            if ($cdOffset > $size || $cdBytes > $size - $cdOffset) {
                throw new ArchiveException('ARC002', 'zip archive is truncated: ' . basename($this->path));
            }
            fseek($handle, $cdOffset);
            $totalUncompressed = 0;
            for ($i = 0; $i < $entries; $i++) {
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
                $name = self::readExact($handle, self::intField($f, 'nameLength'));
                $extra = self::readExact($handle, self::intField($f, 'extraLength'));
                $comment = self::readExact($handle, self::intField($f, 'commentLength'));
                if ($name === null || $extra === null || $comment === null) {
                    throw new ArchiveException('ARC003', 'damaged central directory in: ' . basename($this->path));
                }
                [$compressed, $uncompressed, $localOffset] = $this->zip64EntryValues($f, $extra, $name);
                if ($localOffset > $size) {
                    throw new ArchiveException('ARC002', 'zip archive is truncated: ' . basename($this->path));
                }
                $totalUncompressed += $uncompressed;
                if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                    throw new ArchiveException('SEC005', 'archive expands past the safety limit: ' . basename($this->path));
                }
                $this->entries[] = new ZipEntry(
                    $name,
                    self::intField($f, 'method'),
                    self::intField($f, 'flags'),
                    self::intField($f, 'crc'),
                    $compressed,
                    $uncompressed,
                    $localOffset,
                    self::intField($f, 'external'),
                );
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read the ZIP64 end-of-central-directory record named by its locator.
     *
     * @param resource $handle
     * @return array{0: int, 1: int, 2: int} entries, central directory bytes, offset
     */
    private function readZip64End($handle, string $tail, int $locatorAt, int $size): array
    {
        $locator = unpack('Vdisk/Poffset/Vdisks', substr($tail, $locatorAt + 4, 16));
        if ($locator === false || !is_int($locator['offset']) || $locator['offset'] < 0
            || $locator['offset'] > $size - 56) {
            throw new ArchiveException('ARC013', 'ZIP64 end of central directory is damaged or truncated: ' . basename($this->path));
        }
        if (self::intField($locator, 'disk') !== 0 || self::intField($locator, 'disks') > 1) {
            throw new ArchiveException('ARC013', 'multi-disk ZIP64 archives are not supported: ' . basename($this->path));
        }
        fseek($handle, $locator['offset']);
        $record = fread($handle, 56);
        if ($record === false || strlen($record) < 56 || substr($record, 0, 4) !== "PK\x06\x06") {
            throw new ArchiveException('ARC013', 'ZIP64 end of central directory is damaged or truncated: ' . basename($this->path));
        }
        $f = unpack('Pbytes/vmadeBy/vneeded/Vdisk/VcdDisk/PentriesOnDisk/Pentries/PcdBytes/PcdOffset', substr($record, 4));
        if ($f === false) {
            throw new ArchiveException('ARC013', 'ZIP64 end of central directory is damaged: ' . basename($this->path));
        }
        if (self::intField($f, 'disk') !== 0 || self::intField($f, 'cdDisk') !== 0) {
            throw new ArchiveException('ARC013', 'multi-disk ZIP64 archives are not supported: ' . basename($this->path));
        }
        foreach (['entries', 'cdBytes', 'cdOffset'] as $key) {
            if (!is_int($f[$key]) || $f[$key] < 0) {
                throw new ArchiveException('ARC013', 'ZIP64 archive exceeds the supported limit: ' . basename($this->path));
            }
        }

        return [$f['entries'], $f['cdBytes'], $f['cdOffset']];
    }

    /**
     * Resolve one central directory entry, reading ZIP64 extra field values
     * for each saturated field in specification order: uncompressed size,
     * compressed size, local header offset, then disk start.
     *
     * @param array<array-key, mixed> $f
     * @return array{0: int, 1: int, 2: int} compressed, uncompressed, local offset
     */
    private function zip64EntryValues(array $f, string $extra, string $name): array
    {
        $compressed = self::intField($f, 'compressed');
        $uncompressed = self::intField($f, 'uncompressed');
        $localOffset = self::intField($f, 'localOffset');
        $diskStart = self::intField($f, 'diskStart');
        if ($compressed !== 0xFFFFFFFF && $uncompressed !== 0xFFFFFFFF
            && $localOffset !== 0xFFFFFFFF && $diskStart !== 0xFFFF) {
            return [$compressed, $uncompressed, $localOffset];
        }
        $data = self::zip64ExtraData($extra);
        $at = 0;
        $take = function () use ($data, &$at, $name): int {
            if ($data === null || $at + 8 > strlen($data)) {
                throw new ArchiveException('ARC013', 'ZIP64 entry is missing its ZIP64 extra field values: ' . $name);
            }
            $value = unpack('P', substr($data, $at, 8));
            $at += 8;
            if ($value === false || !is_int($value[1]) || $value[1] < 0) {
                throw new ArchiveException('ARC013', 'ZIP64 entry exceeds the supported limit: ' . $name);
            }

            return $value[1];
        };
        if ($uncompressed === 0xFFFFFFFF) {
            $uncompressed = $take();
        }
        if ($compressed === 0xFFFFFFFF) {
            $compressed = $take();
        }
        if ($localOffset === 0xFFFFFFFF) {
            $localOffset = $take();
        }
        if ($diskStart === 0xFFFF) {
            if ($data === null || $at + 4 > strlen($data)) {
                throw new ArchiveException('ARC013', 'ZIP64 entry is missing its ZIP64 extra field values: ' . $name);
            }
            $disk = unpack('V', substr($data, $at, 4));
            $diskStart = $disk === false ? 1 : self::intField($disk, 1);
        }
        if ($diskStart !== 0) {
            throw new ArchiveException('ARC013', 'multi-disk ZIP64 archives are not supported: ' . basename($this->path));
        }

        return [$compressed, $uncompressed, $localOffset];
    }

    /** The data of extra field 0x0001, or null when absent or malformed. */
    private static function zip64ExtraData(string $extra): ?string
    {
        $at = 0;
        while ($at + 4 <= strlen($extra)) {
            $head = unpack('vid/vbytes', substr($extra, $at, 4));
            if ($head === false) {
                return null;
            }
            $bytes = self::intField($head, 'bytes');
            if ($at + 4 + $bytes > strlen($extra)) {
                return null;
            }
            if (self::intField($head, 'id') === 0x0001) {
                return substr($extra, $at + 4, $bytes);
            }
            $at += 4 + $bytes;
        }

        return null;
    }

    /** @param resource $handle */
    private static function readExact($handle, int $bytes): ?string
    {
        if ($bytes === 0) {
            return '';
        }
        if ($bytes < 0) {
            return null;
        }
        $data = fread($handle, $bytes);

        return $data === false || strlen($data) < $bytes ? null : $data;
    }
}
