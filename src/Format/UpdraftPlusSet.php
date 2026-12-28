<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Format;

use Oyensce\WpBackupVerify\Discovery\SetDiscovery;
use Oyensce\WpBackupVerify\Verify\Verifier;

/** The newest UpdraftPlus set in a folder, for callers that need one set. */
final class UpdraftPlusSet
{
    public const REQUIRED_COMPONENTS = UpdraftPlusFormat::REQUIRED_COMPONENTS;
    public const KNOWN_COMPONENTS = UpdraftPlusFormat::KNOWN_COMPONENTS;

    /** @param array<string, list<string>> $parts component => file paths, split parts in order */
    private function __construct(
        public readonly string $prefix,
        public readonly array $parts,
    ) {}

    /** @return list<string> file names in the folder that look like another format */
    public static function foreignFormatFiles(string $folder): array
    {
        return (new SetDiscovery())->scan($folder)['foreignFiles'];
    }

    public static function discover(string $folder): ?self
    {
        $set = (new SetDiscovery())->newest($folder);

        return $set === null ? null : new self($set->prefix, $set->parts);
    }

    /** @return array{0: string, 1: string, 2: int}|null prefix, component, split index */
    public static function parseFileName(string $name): ?array
    {
        return (new UpdraftPlusFormat())->parseFileName($name);
    }

    /** @return list<string> required components with no file present */
    public function missingComponents(): array
    {
        return array_values(array_filter(
            self::REQUIRED_COMPONENTS,
            fn(string $component): bool => !isset($this->parts[$component]),
        ));
    }

    /** @return list<string> split-part gaps such as uploads part 3 without part 2 */
    public function splitGaps(): array
    {
        $set = new \Oyensce\WpBackupVerify\Discovery\BackupSet($this->prefix, $this->parts);

        return Verifier::splitGaps($set);
    }
}
