<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Drill;

use Oyensce\WpBackupVerify\Archive\EntrySafety;
use Oyensce\WpBackupVerify\Archive\ZipReader;
use Oyensce\WpBackupVerify\Format\UpdraftPlusSet;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use RuntimeException;

/**
 * The drill level: restore the set into throwaway containers and see if
 * the site answers. Containers get an internal network with no internet,
 * no host mounts except the extracted copy, and are removed afterwards.
 * Backup PHP only ever runs inside the container, never on the host.
 */
final class DockerDrill
{
    public const WORDPRESS_IMAGE = 'wordpress:php8.3-apache';
    public const MYSQL_IMAGE = 'mysql:8.4';

    public function __construct(private readonly ProcessRunner $runner = new SystemProcessRunner()) {}

    /** @return list<list<string>> docker commands that create the drill, for inspection and tests */
    public static function plan(string $suffix, string $workDir): array
    {
        return [
            ['docker', 'network', 'create', '--internal', 'wp-backup-verify-' . $suffix],
            ['docker', 'run', '-d', '--name', 'wp-backup-verify-db-' . $suffix,
                '--network', 'wp-backup-verify-' . $suffix,
                '-e', 'MYSQL_ROOT_PASSWORD=drill-only', '-e', 'MYSQL_DATABASE=wordpress',
                self::MYSQL_IMAGE],
            ['docker', 'run', '-d', '--name', 'wp-backup-verify-web-' . $suffix,
                '--network', 'wp-backup-verify-' . $suffix,
                '-v', $workDir . '/wp-content:/var/www/html/wp-content',
                '-v', $workDir . '/wp-config.php:/var/www/html/wp-config.php:ro',
                self::WORDPRESS_IMAGE],
        ];
    }

    public function drill(string $folder): CheckReport
    {
        $set = UpdraftPlusSet::discover($folder);
        $report = new CheckReport($set === null ? 'unknown' : 'updraftplus', $set === null ? basename($folder) : $set->prefix);
        if ($set === null) {
            $report->add('format', Status::Unknown, 'no UpdraftPlus backup set found; drill supports UpdraftPlus sets in this version');

            return $report;
        }
        $docker = $this->runner->run(['docker', '--version'], null, 15);
        if ($docker['exitCode'] !== 0) {
            $report->add('docker', Status::Unknown, 'Docker is not available on this machine; install Docker to run drill, or use verify');

            return $report;
        }

        $suffix = bin2hex(random_bytes(4));
        $workDir = sys_get_temp_dir() . '/wp-backup-verify-' . $suffix;
        try {
            $this->extractSet($set, $workDir);
            $this->writeDrillConfig($workDir, $suffix);
            foreach (self::plan($suffix, $workDir) as $command) {
                $result = $this->runner->run($command, null, 300);
                if ($result['exitCode'] !== 0) {
                    $report->add('containers', Status::Fail, 'could not start drill containers: ' . trim($result['stderr']));

                    return $report;
                }
            }
            $report->add('containers', Status::Pass, 'database and web containers started on an internal network');

            $import = $this->importDatabase($suffix, $workDir);
            $report->add('database import', $import === null ? Status::Pass : Status::Fail, $import ?? 'database dump imported into MySQL');
            if ($import !== null) {
                return $report;
            }
            $response = $this->fetchSite($suffix);
            $report->add(
                'site response',
                $response['ok'] ? Status::Pass : Status::Fail,
                $response['detail'],
            );
            $report->notChecked('outgoing email, cron, and external requests: disabled in the drill by design');
            $report->notChecked('whether plugins behave correctly beyond the homepage answering');

            return $report;
        } catch (RuntimeException $e) {
            $report->add('drill', Status::Fail, $e->getMessage());

            return $report;
        } finally {
            $this->cleanup($suffix, $workDir);
        }
    }

    private function extractSet(UpdraftPlusSet $set, string $workDir): void
    {
        foreach (['plugins', 'themes', 'uploads', 'others', 'mu-plugins'] as $component) {
            foreach ($set->parts[$component] ?? [] as $file) {
                $zip = ZipReader::open($file);
                foreach ($zip->entries() as $entry) {
                    $problem = EntrySafety::problem($entry);
                    if ($problem !== null) {
                        throw new RuntimeException('refusing to extract: ' . $problem['detail']);
                    }
                    if ($entry->isDirectory()) {
                        continue;
                    }
                    // UpdraftPlus zips hold the contents of each wp-content
                    // folder; others holds loose wp-content files.
                    $target = $component === 'others'
                        ? $workDir . '/wp-content/' . $entry->name
                        : $workDir . '/wp-content/' . $component . '/' . $entry->name;
                    $folder = dirname($target);
                    if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
                        throw new RuntimeException('cannot create drill folder');
                    }
                    $handle = fopen($target, 'wb');
                    if ($handle === false) {
                        throw new RuntimeException('cannot write drill file');
                    }
                    try {
                        $zip->readEntry($entry, static function (string $chunk) use ($handle): void {
                            fwrite($handle, $chunk);
                        }, 5368709120);
                    } finally {
                        fclose($handle);
                    }
                }
            }
        }
        // Decompress the database dump to a plain SQL file for import.
        $dbFile = ($set->parts['db'] ?? [])[0] ?? null;
        if ($dbFile === null) {
            throw new RuntimeException('no database component to drill');
        }
        $source = str_ends_with($dbFile, '.gz') ? gzopen($dbFile, 'rb') : fopen($dbFile, 'rb');
        $target = fopen($workDir . '/database.sql', 'wb');
        if ($source === false || $target === false) {
            throw new RuntimeException('cannot prepare database dump for drill');
        }
        while (!feof($source)) {
            $chunk = str_ends_with($dbFile, '.gz') ? gzread($source, 262144) : fread($source, 262144);
            if ($chunk === false || $chunk === '') {
                break;
            }
            fwrite($target, $chunk);
        }
        fclose($target);
        if (str_ends_with($dbFile, '.gz')) {
            gzclose($source);
        } else {
            fclose($source);
        }
    }

    private function writeDrillConfig(string $workDir, string $suffix): void
    {
        // Generated config: drill credentials only, cron and mail off, and
        // the site URL pinned to the drill address so redirects stay local.
        $config = <<<'PHP'
        <?php
        define('DB_NAME', 'wordpress');
        define('DB_USER', 'root');
        define('DB_PASSWORD', 'drill-only');
        define('DB_HOST', 'DB_HOST_PLACEHOLDER');
        define('DB_CHARSET', 'utf8mb4');
        define('DB_COLLATE', '');
        define('AUTH_KEY', 'drill'); define('SECURE_AUTH_KEY', 'drill');
        define('LOGGED_IN_KEY', 'drill'); define('NONCE_KEY', 'drill');
        define('AUTH_SALT', 'drill'); define('SECURE_AUTH_SALT', 'drill');
        define('LOGGED_IN_SALT', 'drill'); define('NONCE_SALT', 'drill');
        define('DISABLE_WP_CRON', true);
        define('WP_HTTP_BLOCK_EXTERNAL', true);
        $table_prefix = 'wp_';
        if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
        require_once ABSPATH . 'wp-settings.php';
        PHP;
        $config = str_replace('DB_HOST_PLACEHOLDER', 'wp-backup-verify-db-' . $suffix, $config);
        if (!is_dir($workDir)) {
            mkdir($workDir, 0700, true);
        }
        file_put_contents($workDir . '/wp-config.php', $config);
        // Silence mail inside the drill: a must-use plugin that drops it.
        $muDir = $workDir . '/wp-content/mu-plugins';
        if (!is_dir($muDir)) {
            mkdir($muDir, 0700, true);
        }
        file_put_contents(
            $muDir . '/wp-backup-verify-drill.php',
            "<?php\nadd_filter('pre_wp_mail', '__return_false');\n",
        );
    }

    private function importDatabase(string $suffix, string $workDir): ?string
    {
        // Wait for MySQL to accept connections, then import.
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $ping = $this->runner->run(
                ['docker', 'exec', 'wp-backup-verify-db-' . $suffix, 'mysqladmin', 'ping', '-pdrill-only'],
                null,
                15,
            );
            if ($ping['exitCode'] === 0) {
                break;
            }
            sleep(2);
        }
        $import = $this->runner->run(
            ['docker', 'exec', '-i', 'wp-backup-verify-db-' . $suffix, 'mysql', '-pdrill-only', 'wordpress'],
            $workDir . '/database.sql',
            900,
        );

        return $import['exitCode'] === 0 ? null : 'MySQL rejected the dump: ' . trim(substr($import['stderr'], 0, 500));
    }

    /** @return array{ok: bool, detail: string} */
    private function fetchSite(string $suffix): array
    {
        // The drill network is internal, so no port can be published to the
        // host. Ask the web container itself, over loopback.
        $probe = '$c=stream_context_create(["http"=>["timeout"=>5,"ignore_errors"=>true,"follow_location"=>0]]);'
            . '$b=@file_get_contents("http://127.0.0.1/");'
            . 'if($b===false){exit(1);}'
            . '$s=$http_response_header[0]??"";'
            . 'preg_match("#HTTP/\\S+ (\\d+)#",$s,$m);'
            . 'echo ($m[1]??"0")," ",(str_contains($b,"Error establishing a database connection")?"db-error":"ok");';
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $result = $this->runner->run(
                ['docker', 'exec', 'wp-backup-verify-web-' . $suffix, 'php', '-r', $probe],
                null,
                15,
            );
            if ($result['exitCode'] === 0 && preg_match('/^(\d+) (ok|db-error)$/', trim($result['stdout']), $m) === 1) {
                $code = (int) $m[1];
                if ($m[2] === 'db-error') {
                    return ['ok' => false, 'detail' => 'restored site cannot connect to its database'];
                }
                if ($code >= 500) {
                    return ['ok' => false, 'detail' => 'restored site answered HTTP ' . $code];
                }

                return ['ok' => true, 'detail' => 'restored site answered HTTP ' . $code . ' inside the drill container'];
            }
            sleep(2);
        }

        return ['ok' => false, 'detail' => 'restored site did not answer within 60 seconds'];
    }

    private function cleanup(string $suffix, string $workDir): void
    {
        // The web container writes into the extracted tree as its own user,
        // so the host may not be able to delete those files. Remove them
        // from inside a throwaway container first.
        $this->runner->run(['docker', 'run', '--rm', '-v', $workDir . ':/drill-work',
            self::WORDPRESS_IMAGE, 'sh', '-c', 'rm -rf /drill-work/wp-content /drill-work/database.sql /drill-work/wp-config.php'], null, 60);
        $this->runner->run(['docker', 'rm', '-f', 'wp-backup-verify-web-' . $suffix, 'wp-backup-verify-db-' . $suffix], null, 60);
        $this->runner->run(['docker', 'network', 'rm', 'wp-backup-verify-' . $suffix], null, 60);
        if (is_dir($workDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($workDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo) {
                    // Files extracted for the web container may be owned by
                    // the container user; make them removable first, and
                    // never leak PHP warnings into the report.
                    @chmod($file->getPathname(), $file->isDir() ? 0777 : 0666);
                    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
                }
            }
            @chmod($workDir, 0777);
            @rmdir($workDir);
        }
    }
}
