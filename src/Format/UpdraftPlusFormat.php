<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Format;

/**
 * UpdraftPlus naming: backup_<date>-<time>_<site>_<nonce>-<component>[<part>].<ext>
 * Components: db (.gz, .sql.gz, .sql, .gz.crypt), plugins, themes, uploads,
 * others, mu-plugins, wpcore (.zip, split parts numbered from 2).
 */
final class UpdraftPlusFormat implements BackupFormat
{
    public const REQUIRED_COMPONENTS = ['db', 'plugins', 'themes', 'uploads', 'others'];
    public const KNOWN_COMPONENTS = ['db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins', 'wpcore'];

    public function name(): string
    {
        return 'updraftplus';
    }

    public function parseFileName(string $name): ?array
    {
        $pattern = '/^(backup_.+?)-(' . implode('|', self::KNOWN_COMPONENTS) . ')(\d*)\.(zip|gz|sql\.gz|sql|gz\.crypt)$/';
        if (preg_match($pattern, $name, $m) !== 1) {
            return null;
        }
        if ($m[2] === 'db' && !str_contains($m[4], 'gz') && $m[4] !== 'sql') {
            return null;
        }
        if ($m[2] !== 'db' && $m[4] !== 'zip') {
            return null;
        }

        return [$m[1], $m[2], $m[3] === '' ? 1 : (int) $m[3]];
    }

    public function requiredComponents(): array
    {
        return self::REQUIRED_COMPONENTS;
    }

    public function looksLike(string $name): bool
    {
        return str_starts_with($name, 'backup_');
    }
}
