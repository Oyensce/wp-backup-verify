<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Discovery;

/** One backup run: its component files, split parts in order. */
final readonly class BackupSet
{
    /**
     * @param array<string, list<string>> $parts component => file paths
     * @param list<string> $duplicates file names repeating a component part
     */
    public function __construct(
        public string $prefix,
        public array $parts,
        public array $duplicates = [],
    ) {}

    public function totalBytes(): int
    {
        $total = 0;
        foreach ($this->parts as $files) {
            foreach ($files as $file) {
                $total += (int) filesize($file);
            }
        }

        return $total;
    }

    public function newestMtime(): int
    {
        $newest = 0;
        foreach ($this->parts as $files) {
            foreach ($files as $file) {
                $newest = max($newest, (int) filemtime($file));
            }
        }

        return $newest;
    }
}
