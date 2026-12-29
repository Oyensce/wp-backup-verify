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
        // Full core schema, like a real dump: WordPress refuses to render
        // against stub tables, and the drill imports this into MySQL.
        $schema = [
            'options' => 'option_id bigint unsigned NOT NULL auto_increment, option_name varchar(191) NOT NULL default \'\', option_value longtext NOT NULL, autoload varchar(20) NOT NULL default \'yes\', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)',
            'users' => 'ID bigint unsigned NOT NULL auto_increment, user_login varchar(60) NOT NULL default \'\', user_pass varchar(255) NOT NULL default \'\', user_nicename varchar(50) NOT NULL default \'\', user_email varchar(100) NOT NULL default \'\', user_url varchar(100) NOT NULL default \'\', user_registered datetime NOT NULL default \'0000-00-00 00:00:00\', user_activation_key varchar(255) NOT NULL default \'\', user_status int NOT NULL default 0, display_name varchar(250) NOT NULL default \'\', PRIMARY KEY (ID)',
            'usermeta' => 'umeta_id bigint unsigned NOT NULL auto_increment, user_id bigint unsigned NOT NULL default 0, meta_key varchar(255) default NULL, meta_value longtext, PRIMARY KEY (umeta_id)',
            'posts' => 'ID bigint unsigned NOT NULL auto_increment, post_author bigint unsigned NOT NULL default 0, post_date datetime NOT NULL default \'0000-00-00 00:00:00\', post_date_gmt datetime NOT NULL default \'0000-00-00 00:00:00\', post_content longtext NOT NULL, post_title text NOT NULL, post_excerpt text NOT NULL, post_status varchar(20) NOT NULL default \'publish\', comment_status varchar(20) NOT NULL default \'open\', ping_status varchar(20) NOT NULL default \'open\', post_password varchar(255) NOT NULL default \'\', post_name varchar(200) NOT NULL default \'\', to_ping text NOT NULL, pinged text NOT NULL, post_modified datetime NOT NULL default \'0000-00-00 00:00:00\', post_modified_gmt datetime NOT NULL default \'0000-00-00 00:00:00\', post_content_filtered longtext NOT NULL, post_parent bigint unsigned NOT NULL default 0, guid varchar(255) NOT NULL default \'\', menu_order int NOT NULL default 0, post_type varchar(20) NOT NULL default \'post\', post_mime_type varchar(100) NOT NULL default \'\', comment_count bigint NOT NULL default 0, PRIMARY KEY (ID)',
            'postmeta' => 'meta_id bigint unsigned NOT NULL auto_increment, post_id bigint unsigned NOT NULL default 0, meta_key varchar(255) default NULL, meta_value longtext, PRIMARY KEY (meta_id)',
            'comments' => 'comment_ID bigint unsigned NOT NULL auto_increment, comment_post_ID bigint unsigned NOT NULL default 0, comment_author tinytext NOT NULL, comment_author_email varchar(100) NOT NULL default \'\', comment_author_url varchar(200) NOT NULL default \'\', comment_author_IP varchar(100) NOT NULL default \'\', comment_date datetime NOT NULL default \'0000-00-00 00:00:00\', comment_date_gmt datetime NOT NULL default \'0000-00-00 00:00:00\', comment_content text NOT NULL, comment_karma int NOT NULL default 0, comment_approved varchar(20) NOT NULL default \'1\', comment_agent varchar(255) NOT NULL default \'\', comment_type varchar(20) NOT NULL default \'comment\', comment_parent bigint unsigned NOT NULL default 0, user_id bigint unsigned NOT NULL default 0, PRIMARY KEY (comment_ID)',
            'commentmeta' => 'meta_id bigint unsigned NOT NULL auto_increment, comment_id bigint unsigned NOT NULL default 0, meta_key varchar(255) default NULL, meta_value longtext, PRIMARY KEY (meta_id)',
            'terms' => 'term_id bigint unsigned NOT NULL auto_increment, name varchar(200) NOT NULL default \'\', slug varchar(200) NOT NULL default \'\', term_group bigint NOT NULL default 0, PRIMARY KEY (term_id)',
            'termmeta' => 'meta_id bigint unsigned NOT NULL auto_increment, term_id bigint unsigned NOT NULL default 0, meta_key varchar(255) default NULL, meta_value longtext, PRIMARY KEY (meta_id)',
            'term_taxonomy' => 'term_taxonomy_id bigint unsigned NOT NULL auto_increment, term_id bigint unsigned NOT NULL default 0, taxonomy varchar(32) NOT NULL default \'\', description longtext NOT NULL, parent bigint unsigned NOT NULL default 0, count bigint NOT NULL default 0, PRIMARY KEY (term_taxonomy_id)',
            'term_relationships' => 'object_id bigint unsigned NOT NULL default 0, term_taxonomy_id bigint unsigned NOT NULL default 0, term_order int NOT NULL default 0, PRIMARY KEY (object_id, term_taxonomy_id)',
            'links' => 'link_id bigint unsigned NOT NULL auto_increment, link_url varchar(255) NOT NULL default \'\', link_name varchar(255) NOT NULL default \'\', link_image varchar(255) NOT NULL default \'\', link_target varchar(25) NOT NULL default \'\', link_description varchar(255) NOT NULL default \'\', link_visible varchar(20) NOT NULL default \'Y\', link_owner bigint unsigned NOT NULL default 1, link_rating int NOT NULL default 0, link_updated datetime NOT NULL default \'0000-00-00 00:00:00\', link_rel varchar(255) NOT NULL default \'\', link_notes mediumtext NOT NULL, link_rss varchar(255) NOT NULL default \'\', PRIMARY KEY (link_id)',
        ];
        $sql = "-- dummy dump\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";
        foreach ($schema as $table => $columns) {
            $sql .= "CREATE TABLE `wp_{$table}` ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n";
        }
        $sql .= 'INSERT INTO `wp_options` (option_id, option_name, option_value, autoload) VALUES '
            . "(1,'siteurl','http://dummy.example','yes'),(2,'home','http://dummy.example','yes'),"
            . "(3,'blogname','Dummy Site','yes'),(4,'blogdescription','Just a dummy','yes'),"
            . "(5,'active_plugins','a:1:{i:0;s:29:\"dummy-plugin/dummy-plugin.php\";}','yes'),"
            . "(6,'template','dummy-theme','yes'),(7,'stylesheet','dummy-theme','yes'),"
            . "(8,'db_version','57155','yes'),(9,'initial_db_version','57155','yes'),"
            . "(10,'WPLANG','','yes'),(11,'permalink_structure','','yes'),"
            . "(12,'users_can_register','0','yes'),(13,'admin_email','admin@dummy.example','yes'),"
            . "(14,'default_role','subscriber','yes'),(15,'show_on_front','posts','yes'),"
            . "(16,'posts_per_page','10','yes'),(17,'date_format','F j, Y','yes'),"
            . "(18,'time_format','g:i a','yes'),(19,'timezone_string','','yes'),"
            . "(20,'gmt_offset','0','yes'),(21,'default_category','1','yes'),"
            . "(22,'default_comment_status','open','yes'),(23,'blog_public','1','yes'),"
            . "(24,'rewrite_rules','','yes'),(25,'cron','a:0:{}','yes');\n";
        $sql .= 'INSERT INTO `wp_users` (ID, user_login, user_pass, user_nicename, user_email, user_registered, display_name) '
            . "VALUES (1,'dummy-admin','\$P\$dummyhashnotreal','dummy-admin','admin@dummy.example','2026-01-01 00:00:00','Dummy Admin');\n";
        $sql .= 'INSERT INTO `wp_usermeta` (umeta_id, user_id, meta_key, meta_value) VALUES '
            . "(1,1,'wp_capabilities','a:1:{s:13:\"administrator\";b:1;}'),(2,1,'wp_user_level','10'),"
            . "(3,1,'nickname','dummy-admin'),(4,1,'first_name',''),(5,1,'last_name','');\n";
        $sql .= 'INSERT INTO `wp_posts` (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, post_modified, post_modified_gmt, guid, post_type) '
            . "VALUES (1,1,'2026-01-01 00:00:00','2026-01-01 00:00:00','Dummy post content.','Hello; it''s a dummy post','','publish','hello-dummy','2026-01-01 00:00:00','2026-01-01 00:00:00','http://dummy.example/?p=1','post');\n";
        $sql .= "INSERT INTO `wp_terms` (term_id, name, slug, term_group) VALUES (1,'Uncategorized','uncategorized',0);\n";
        $sql .= "INSERT INTO `wp_term_taxonomy` (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES (1,1,'category','',0,1);\n";
        $sql .= "INSERT INTO `wp_term_relationships` (object_id, term_taxonomy_id, term_order) VALUES (1,1,0);\n";
        if ($truncated) {
            return $sql . "INSERT INTO `wp_posts` (ID, post_title) VALUES (2,'cut off in the mid";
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

    /**
     * A set that verifies cleanly but cannot run: the active dummy plugin
     * parses and carries a valid header, yet throws as soon as WordPress
     * loads it, so WP-CLI cannot read the installation in the drill:
     * `wp core is-installed` alone would miss this, `wp eval` does not.
     */
    public static function brokenInstallationSet(string $folder): string
    {
        self::healthySet($folder);
        self::zip($folder . '/' . self::PREFIX . '-plugins.zip', ['dummy-plugin/dummy-plugin.php' =>
            "<?php\n/**\n * Plugin Name: Dummy Plugin\n * Version: 1.0.0\n * Requires PHP: 8.0\n */\n"
            . "throw new RuntimeException('dummy broken plugin');\n"]);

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
        file_put_contents($folder . '/dummy-site.daf', "not a real duplicator archive\n");

        return $folder;
    }

    /**
     * Dummy All-in-One WP Migration archive built to the documented
     * container layout: 4377-byte headers (name 255, size 14, mtime 12,
     * prefix 4096), raw payloads, all-zero end block. Invented data only.
     *
     * @param array<string, string> $extraEntries path => contents
     */
    public static function wpressSet(string $folder, array $extraEntries = []): string
    {
        self::ensureFolder($folder);
        $entries = [
            'package.json' => '{"SiteURL":"http://dummy.example","WordPress":{"Version":"6.8"}}',
            'database.sql' => self::sqlDump(),
            'wp-content/uploads/2026/01/photo.txt' => "dummy upload\n",
        ] + $extraEntries;
        $archive = '';
        foreach ($entries as $path => $contents) {
            $name = basename($path);
            $prefix = dirname($path);
            $archive .= pack(
                'a255a14a12a4096',
                $name,
                (string) strlen($contents),
                '1767225600',
                $prefix === '.' ? '' : $prefix
            ) . $contents;
        }
        $archive .= pack('a4377', '');
        file_put_contents($folder . '/dummy-site-20260101.wpress', $archive);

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
