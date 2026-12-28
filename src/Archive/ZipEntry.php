<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

final readonly class ZipEntry
{
    public function __construct(
        public string $name,
        public int $method,
        public int $flags,
        public int $crc,
        public int $compressedBytes,
        public int $uncompressedBytes,
        public int $localOffset,
        public int $externalAttributes,
    ) {}

    public function isDirectory(): bool
    {
        return str_ends_with($this->name, '/');
    }

    public function isEncrypted(): bool
    {
        return ($this->flags & 1) !== 0;
    }
}
