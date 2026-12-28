<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Format;

/**
 * Finds one UpdraftPlus backup set in a folder.
 *
 * Set files share a prefix and end in a component suffix, for example
 * backup_2026-01-01-1200_MySite_abc123def456-db.gz and
 * backup_2026-01-01-1200_MySite_abc123def456-uploads2.zip for split parts.
 */
final class UpdraftPlusSet
{
    public const REQUIRED_COMPONENTS = ['db', 'plugins', 'themes', 'uploads', 'others'];
    public const KNOWN_COMPONENTS = ['db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins', 'wpcore'];

    /** @param array<string, list<string>> $parts component => file paths, split parts in order */
    private function __construct(
        public readonly string $prefix,
        public readonly array $parts,
    ) {}

    /** @return list<string> file names in the folder that look like another format */
    public static function foreignFormatFiles(string $folder): array
    {
        $found = [];
        foreach (scandir($folder) ?: [] as $name) {
            if (str_ends_with($name, '.wpress') || str_ends_with($name, '.daf')
                || str_ends_with($name, 'installer.php')) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /** The newest complete-looking set in the folder, or null when none matches. */
    public static function discover(string $folder): ?self
    {
        $sets = [];
        foreach (scandir($folder) ?: [] as $name) {
            $parsed = self::parseFileName($name);
            if ($parsed === null) {
                continue;
            }
            [$prefix, $component, $splitIndex] = $parsed;
            $sets[$prefix][$component][$splitIndex] = $folder . '/' . $name;
        }
        if ($sets === []) {
            return null;
        }
        // Prefixes start with the backup date, so the last one is newest.
        ksort($sets);
        $prefix = (string) array_key_last($sets);
        $parts = [];
        foreach ($sets[$prefix] as $component => $files) {
            ksort($files);
            $parts[$component] = array_values($files);
        }

        return new self($prefix, $parts);
    }

    /** @return array{0: string, 1: string, 2: int}|null prefix, component, split index */
    public static function parseFileName(string $name): ?array
    {
        $pattern = '/^(backup_.+?)-(' . implode('|', self::KNOWN_COMPONENTS) . ')(\d*)\.(zip|gz|sql\.gz|sql|gz\.crypt)$/';
        if (preg_match($pattern, $name, $m) !== 1) {
            return null;
        }
        $component = $m[2];
        if ($component === 'db' && !str_contains($m[4], 'gz') && $m[4] !== 'sql') {
            return null;
        }
        if ($component !== 'db' && $m[4] !== 'zip') {
            return null;
        }

        return [$m[1], $component, $m[3] === '' ? 1 : (int) $m[3]];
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
        $gaps = [];
        foreach ($this->parts as $component => $files) {
            $indexes = [];
            foreach ($files as $file) {
                $parsed = self::parseFileName(basename($file));
                $indexes[] = $parsed[2] ?? 1;
            }
            sort($indexes);
            for ($expected = 1; $indexes !== [] && $expected <= max($indexes); $expected++) {
                if (!in_array($expected, $indexes, true)) {
                    $gaps[] = $component . ' part ' . $expected;
                }
            }
        }

        return $gaps;
    }
}
