<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Format;

/**
 * One backup plugin's file naming. A new format implements this, ships
 * dummy fixtures, and only then may report anything but UNKNOWN.
 */
interface BackupFormat
{
    public function name(): string;

    /** @return array{0: string, 1: string, 2: int}|null prefix, component, split index */
    public function parseFileName(string $name): ?array;

    /** @return list<string> */
    public function requiredComponents(): array;

    /** True when the file name looks like this format but cannot be verified yet. */
    public function looksLike(string $name): bool;
}
