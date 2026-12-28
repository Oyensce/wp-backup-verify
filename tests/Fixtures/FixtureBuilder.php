<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Fixtures;

use RuntimeException;
use ZipArchive;

/**
 * Builds dummy UpdraftPlus-like backup sets from invented data only.
 * No real site, user, or secret is used anywhere in the fixtures.
 */
final class FixtureBuilder
{
    public const PREFIX = 'backup_2026-01-01-1200_DummySite_abc123def456';

    public static function sqlDump(bool $truncated = false): string
    {
        $tables = ['options', 'users', 'usermeta', 'posts', 'postmeta', 'comments',
            'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'links'];
        $sql = "-- dummy dump\n";
        // Columns must match the INSERTs below: the drill imports this
        // dump into a real MySQL, which rejects mismatched value counts.
        $columns = [
            'options' => 'option_id bigint NOT NULL, option_name varchar(191) NOT NULL, option_value longtext',
            'users' => 'ID bigint NOT NULL, user_login varchar(60) NOT NULL, user_pass varchar(255) NOT NULL',
            'posts' => 'ID bigint NOT NULL, post_title text',
        ];
        foreach ($tables as $table) {
            $sql .= "CREATE TABLE `wp_{$table}` (" . ($columns[$table] ?? 'id bigint NOT NULL') . ");\n";
        }
        $sql .= "INSERT INTO `wp_options` VALUES (1,'siteurl','http://dummy.example');\n";
        $sql .= "INSERT INTO `wp_users` VALUES (1,'dummy-admin','\$P\$dummyhashnotreal');\n";
        $sql .= "INSERT INTO `wp_posts` VALUES (1,'Hello; it''s a dummy post');\n";
        if ($truncated) {
            return $sql . "INSERT INTO `wp_posts` VALUES (2,'cut off in the mid";
        }

        return $sql . "-- dump complete\n";
    }

    /** Creates a healthy set in $folder and returns the folder. */
    public static function healthySet(string $folder): string
    {
        self::ensureFolder($folder);
        $prefix = $folder . '/' . self::PREFIX;
        file_put_contents($prefix . '-db.gz', gzencode(self::sqlDump()));
        self::zip($prefix . '-plugins.zip', ['dummy-plugin/dummy-plugin.php' => "<?php // dummy\n"]);
        self::zip($prefix . '-themes.zip', ['dummy-theme/style.css' => "/* dummy */\n"]);
        self::zip($prefix . '-uploads.zip', ['2026/01/photo.txt' => "dummy upload\n"]);
        self::zip($prefix . '-others.zip', [
            'wp-config.php' => "<?php define('DB_PASSWORD', 'dummy-secret-value');\n",
            'index.php' => "<?php // dummy\n",
        ]);

        return $folder;
    }

    public static function truncatedArchiveSet(string $folder): string
    {
        self::healthySet($folder);
        $file = $folder . '/' . self::PREFIX . '-plugins.zip';
        $bytes = (string) file_get_contents($file);
        file_put_contents($file, substr($bytes, 0, intdiv(strlen($bytes), 2)));

        return $folder;
    }

    public static function missingPartSet(string $folder): string
    {
        self::healthySet($folder);
        unlink($folder . '/' . self::PREFIX . '-uploads.zip');
        // Split part 2 without part 1 is also a missing part.
        self::zip($folder . '/' . self::PREFIX . '-uploads2.zip', ['more.txt' => "dummy\n"]);

        return $folder;
    }

    public static function truncatedSqlSet(string $folder): string
    {
        self::healthySet($folder);
        file_put_contents($folder . '/' . self::PREFIX . '-db.gz', gzencode(self::sqlDump(true)));

        return $folder;
    }

    public static function dangerousPathSet(string $folder): string
    {
        self::healthySet($folder);
        self::zip($folder . '/' . self::PREFIX . '-uploads.zip', [
            '../evil.php' => "<?php // must never be extracted\n",
            'photo.txt' => "dummy\n",
        ]);

        return $folder;
    }

    public static function symlinkSet(string $folder): string
    {
        self::healthySet($folder);
        $file = $folder . '/' . self::PREFIX . '-uploads.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('cannot build fixture zip');
        }
        $zip->addFromString('link-to-etc', '/etc/passwd');
        $zip->setExternalAttributesName('link-to-etc', ZipArchive::OPSYS_UNIX, (0o120777 << 16));
        $zip->addFromString('photo.txt', "dummy\n");
        $zip->close();

        return $folder;
    }

    public static function encryptedSet(string $folder): string
    {
        self::healthySet($folder);
        $file = $folder . '/' . self::PREFIX . '-plugins.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('cannot build fixture zip');
        }
        $zip->setPassword('correct-password');
        $zip->addFromString('dummy-plugin/dummy-plugin.php', "<?php // dummy\n");
        if (!$zip->setEncryptionName('dummy-plugin/dummy-plugin.php', ZipArchive::EM_AES_256)) {
            $zip->close();
            throw new RuntimeException('zip encryption is not available in this PHP build');
        }
        $zip->close();

        return $folder;
    }

    public static function foreignFormatFolder(string $folder): string
    {
        self::ensureFolder($folder);
        file_put_contents($folder . '/dummy-site.wpress', "not a real wpress archive\n");

        return $folder;
    }

    /** @param array<string, string> $entries */
    private static function zip(string $file, array $entries): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('cannot build fixture zip: ' . $file);
        }
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    private static function ensureFolder(string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
            throw new RuntimeException('cannot create fixture folder');
        }
    }
}
