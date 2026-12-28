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
            'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'links'];
        $sql = "-- dummy dump\n";
        // Columns must match the INSERTs below: the drill imports this
        // dump into a real MySQL, which rejects mismatched value counts.
        $columns = [
            'options' => 'option_id bigint NOT NULL, option_name varchar(191) NOT NULL, option_value longtext',
            'users' => 'ID bigint NOT NULL, user_login varchar(60) NOT NULL, user_pass varchar(255) NOT NULL',
            'usermeta' => 'umeta_id bigint NOT NULL, user_id bigint NOT NULL, meta_key varchar(255), meta_value longtext',
            'posts' => 'ID bigint NOT NULL, post_title text, post_type varchar(20), guid varchar(255)',
            'postmeta' => 'meta_id bigint NOT NULL, post_id bigint NOT NULL, meta_key varchar(255), meta_value longtext',
        ];
        foreach ($tables as $table) {
            $sql .= "CREATE TABLE `wp_{$table}` (" . ($columns[$table] ?? 'id bigint NOT NULL')
                . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n";
        }
        $sql .= "INSERT INTO `wp_options` VALUES (1,'siteurl','http://dummy.example'),"
            . "(2,'home','http://dummy.example'),"
            . "(3,'active_plugins','a:1:{i:0;s:29:\"dummy-plugin/dummy-plugin.php\";}'),"
            . "(4,'template','dummy-theme'),(5,'stylesheet','dummy-theme'),(6,'db_version','57155');\n";
        $sql .= "INSERT INTO `wp_users` VALUES (1,'dummy-admin','\$P\$dummyhashnotreal');\n";
        $sql .= "INSERT INTO `wp_usermeta` VALUES (1,1,'wp_capabilities','a:1:{s:13:\"administrator\";b:1;}');\n";
        $sql .= "INSERT INTO `wp_posts` VALUES (1,'Hello; it''s a dummy post','post','http://dummy.example/?p=1');\n";
        if ($truncated) {
            return $sql . "INSERT INTO `wp_posts` VALUES (2,'cut off in the mid','post','x'";
        }

        return $sql . "-- Dump completed on 2026-01-01\n";
    }

    /** Creates a healthy set in $folder and returns the folder. */
    public static function healthySet(string $folder): string
    {
        self::ensureFolder($folder);
        $prefix = $folder . '/' . self::PREFIX;
        file_put_contents($prefix . '-db.gz', gzencode(self::sqlDump()));
        self::zip($prefix . '-plugins.zip', ['dummy-plugin/dummy-plugin.php' =>
            "<?php\n/**\n * Plugin Name: Dummy Plugin\n * Version: 1.0.0\n * Requires PHP: 8.0\n */\n"]);
        self::zip($prefix . '-themes.zip', ['dummy-theme/style.css' =>
            "/*\nTheme Name: Dummy Theme\nVersion: 1.0.0\n*/\nbody { color: #111; }\n",
            'dummy-theme/index.php' => '<?php ?><!doctype html><html><head><title>Dummy Site</title>'
            . '<link rel="stylesheet" href="/wp-content/themes/dummy-theme/style.css"></head>'
            . "<body><h1>Dummy Site</h1><p>Restored dummy homepage.</p></body></html>\n"]);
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
