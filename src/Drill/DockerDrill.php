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
    // Pinned WP-CLI image (digest at pin time:
    // sha256:50ab25a2d8495c847057edad73787e26b8246c984d238090efe0cc001e93897c),
    // matching the php8.3 web image, so a drill result is reproducible.
    public const WP_CLI_IMAGE = 'wordpress:cli-3.0.1-php8.3';

    public function __construct(private readonly ProcessRunner $runner = new SystemProcessRunner()) {}

    /** @return list<list<string>> docker commands that create the drill, for inspection and tests */
    public static function plan(string $suffix, string $workDir, string $dbImage = self::MYSQL_IMAGE): array
    {
        return [
            // Pull first, while the host still has its normal network; the
            // drill containers themselves only get the internal network.
            ['docker', 'pull', $dbImage],
            ['docker', 'pull', self::WORDPRESS_IMAGE],
            ['docker', 'pull', self::WP_CLI_IMAGE],
            ['docker', 'network', 'create', '--internal', 'wp-backup-verify-' . $suffix],
            ['docker', 'run', '-d', '--name', 'wp-backup-verify-db-' . $suffix,
                '--network', 'wp-backup-verify-' . $suffix,
                '-e', 'MYSQL_ROOT_PASSWORD=drill-only',
                '-e', 'MARIADB_ROOT_PASSWORD=drill-only',
                '-e', 'MYSQL_DATABASE=wordpress',
                '-e', 'MARIADB_DATABASE=wordpress', '-e', 'MYSQL_DATABASE=wordpress',
                $dbImage],
            ['docker', 'run', '-d', '--name', 'wp-backup-verify-web-' . $suffix,
                '--network', 'wp-backup-verify-' . $suffix,
                '-v', $workDir . '/wp-content:/var/www/html/wp-content',
                '-v', $workDir . '/wp-config.php:/var/www/html/wp-config.php:ro',
                self::WORDPRESS_IMAGE],
        ];
    }

    /**
     * Decide DRL007 from the WP-CLI pull and run results.
     *
     * A pull failure is UNKNOWN, never PASS, and names the image. Only
     * WP-CLI exit codes of 0 are PASS; anything else the commands ran
     * and reported is FAIL.
     *
     * @param array{exitCode: int, stdout: string, stderr: string}|null $result
     * @return array{status: Status, detail: string}
     */
    public static function wpCliOutcome(?string $pullError, ?array $result): array
    {
        if ($pullError !== null) {
            return ['status' => Status::Unknown, 'detail' => 'WP-CLI image ' . self::WP_CLI_IMAGE
                . ' could not be pulled; installation readability is unproven'
                . ($pullError === '' ? '' : ': ' . $pullError)];
        }
        if ($result === null) {
            return ['status' => Status::Unknown, 'detail' => 'WP-CLI image ' . self::WP_CLI_IMAGE
                . ' was not run; installation readability is unproven'];
        }
        if ($result['exitCode'] === 0) {
            return ['status' => Status::Pass, 'detail' => 'WP-CLI (' . self::WP_CLI_IMAGE
                . ') reads the installation and reports it installed'];
        }
        if (str_contains($result['stderr'], 'Unable to find image')
            || str_contains($result['stderr'], 'pull access denied')) {
            return ['status' => Status::Unknown, 'detail' => 'WP-CLI image ' . self::WP_CLI_IMAGE
                . ' could not be pulled; installation readability is unproven: '
                . trim(substr($result['stderr'], 0, 300))];
        }

        return ['status' => Status::Fail, 'detail' => 'WP-CLI cannot read the installation: '
            . trim(substr($result['stderr'] . $result['stdout'], 0, 300))];
    }

    public function drill(string $folder): CheckReport
    {
        $started = microtime(true);
        $set = UpdraftPlusSet::discover($folder);
        $report = new CheckReport($set === null ? 'unknown' : 'updraftplus', $set === null ? basename($folder) : $set->prefix);
        if ($set === null) {
            $report->add('format', Status::Unknown, 'no UpdraftPlus backup set found; drill supports UpdraftPlus sets in this version');

            return $report;
        }
        $docker = $this->runner->run(['docker', '--version'], null, 15);
        if ($docker['exitCode'] !== 0) {
            $report->add('docker', Status::Unknown, 'Docker is not available on this machine; install Docker to run drill, or use verify');
            $report->notChecked('drill rules DRL001-DRL018: Docker is not available');

            return $report;
        }

        $dbImage = getenv('WP_BACKUP_VERIFY_DB_IMAGE');
        $dbImage = is_string($dbImage) && $dbImage !== '' ? $dbImage : self::MYSQL_IMAGE;
        $suffix = bin2hex(random_bytes(4));
        $workDir = sys_get_temp_dir() . '/wp-backup-verify-' . $suffix;
        try {
            $extracted = $this->extractSet($set, $workDir);
            $report->rule('DRL006', Status::Pass, $extracted . ' files extracted into the drill folder');
            $this->writeDrillConfig($workDir, $suffix);
            $report->rule('DRL002', Status::Pass, 'temporary wp-config created with drill-only credentials, cron and mail off');
            $wpCliPullError = null;
            foreach (self::plan($suffix, $workDir, $dbImage) as $command) {
                $result = $this->runner->run($command, null, 300);
                if ($result['exitCode'] !== 0) {
                    // A failed WP-CLI pull must not abort the drill: the
                    // rest of the restore can still be proven, and DRL007
                    // reports UNKNOWN naming the image that could not be
                    // pulled. Any other plan failure still aborts.
                    if ($command === ['docker', 'pull', self::WP_CLI_IMAGE]) {
                        $wpCliPullError = trim(substr($result['stderr'] . $result['stdout'], 0, 300));
                        continue;
                    }
                    $report->rule('DRL001', Status::Fail, 'could not start drill containers: ' . trim(substr($result['stderr'], 0, 300)));
                    $this->finishDrill($report, $suffix, $workDir, $started);

                    return $report;
                }
            }
            $report->rule('DRL001', Status::Pass, 'WordPress core container ' . self::WORDPRESS_IMAGE
                . ' and database container ' . $dbImage . ' started on an internal network');

            $ready = $this->waitForDatabase($suffix);
            $report->rule(
                'DRL003',
                $ready ? Status::Pass : Status::Fail,
                $ready ? 'database container accepts connections' : 'database container never became ready'
            );
            if (!$ready) {
                $this->finishDrill($report, $suffix, $workDir, $started);

                return $report;
            }
            $import = $this->importDatabase($suffix, $workDir);
            $report->rule(
                'DRL004',
                $import === null ? Status::Pass : Status::Fail,
                $import ?? 'database dump imported without error'
            );
            if ($import !== null) {
                $this->finishDrill($report, $suffix, $workDir, $started);

                return $report;
            }
            $this->countRule($report, $suffix, $set);
            $this->probeRules($report, $suffix, $set, $workDir, $wpCliPullError);
            $report->notChecked('outgoing email and cron: disabled in the drill by design');
            $report->notChecked('whether plugins behave correctly beyond loading and the homepage answering');
            $this->finishDrill($report, $suffix, $workDir, $started);

            return $report;
        } catch (RuntimeException $e) {
            $report->add('drill', Status::Fail, $e->getMessage());
            $this->finishDrill($report, $suffix, $workDir, $started);

            return $report;
        }
    }

    private function finishDrill(CheckReport $report, string $suffix, string $workDir, float $started): void
    {
        $this->cleanup($suffix, $workDir);
        $left = $this->runner->run(
            ['docker', 'ps', '-a', '--filter', 'name=wp-backup-verify-' . $suffix, '--format', '{{.Names}}'],
            null,
            30,
        );
        $clean = trim($left['stdout']) === '' && !is_dir($workDir);
        $report->rule(
            'DRL018',
            $clean ? Status::Pass : Status::Fail,
            $clean ? 'containers, network, and extracted copy removed'
                : 'drill resources may remain: check docker ps and ' . $workDir
        );
        $report->durationSeconds = microtime(true) - $started;
    }

    private function waitForDatabase(string $suffix): bool
    {
        for ($attempt = 0; $attempt < 60; $attempt++) {
            // Ping alone passes against the temporary init server; a real
            // query with the drill password proves the server is ready.
            $ping = $this->runner->run(
                ['docker', 'exec', 'wp-backup-verify-db-' . $suffix, 'sh', '-c',
                    'exec "$(command -v mysql || command -v mariadb)" -pdrill-only -e "SELECT 1" wordpress'],
                null,
                15,
            );
            if ($ping['exitCode'] === 0) {
                return true;
            }
            sleep(2);
        }

        return false;
    }

    private function countRule(CheckReport $report, string $suffix, UpdraftPlusSet $set): void
    {
        $query = $this->runner->run(
            ['docker', 'exec', 'wp-backup-verify-db-' . $suffix, 'sh', '-c',
                'exec "$(command -v mysql || command -v mariadb)" -N -pdrill-only wordpress '
                . '-e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"'],
            null,
            30,
        );
        $imported = $query['exitCode'] === 0 ? (int) trim($query['stdout']) : -1;
        $report->rule(
            'DRL005',
            $imported > 0 ? Status::Pass : Status::Fail,
            $imported > 0 ? $imported . ' tables present after import'
                : 'could not count tables after import'
        );
    }

    private function probeRules(
        CheckReport $report,
        string $suffix,
        UpdraftPlusSet $set,
        string $workDir,
        ?string $wpCliPullError = null,
    ): void {
        $home = $this->probe($suffix, '/');
        $homeOk = $home !== null && $home['code'] >= 200 && $home['code'] < 400 && !$home['dbError'];
        $report->rule(
            'DRL009',
            $homeOk ? Status::Pass : Status::Fail,
            $home === null ? 'homepage did not answer'
                : 'homepage answered HTTP ' . $home['code'] . ($home['dbError'] ? ' with a database error' : '')
        );
        $report->rule(
            'DRL014',
            $home !== null && $home['bytes'] > 0 ? Status::Pass : Status::Fail,
            $home === null ? 'homepage did not answer'
                : 'homepage body is ' . $home['bytes'] . ' bytes, HTTP ' . $home['code']
                . ($home['bytes'] === 0 ? ', headers: ' . substr($home['headers'], 0, 300) : '')
        );

        $login = $this->probe($suffix, '/wp-login.php');
        $report->rule(
            'DRL010',
            $login !== null && $login['code'] === 200 && $login['loginForm'] ? Status::Pass : Status::Fail,
            $login === null ? 'login page did not answer' : 'login page answered HTTP ' . $login['code']
        );

        $rest = $this->probe($suffix, '/wp-json/');
        $report->rule(
            'DRL011',
            $rest !== null && $rest['code'] >= 200 && $rest['code'] < 500 ? Status::Pass : Status::Fail,
            $rest === null ? 'REST API did not answer' : 'REST API answered HTTP ' . $rest['code']
        );

        $upgrade = $this->probe($suffix, '/wp-admin/upgrade.php');
        $report->rule(
            'DRL008',
            $upgrade !== null && $upgrade['code'] < 500 ? Status::Pass : Status::Fail,
            $upgrade === null ? 'upgrade page did not answer' : 'upgrade page answered HTTP ' . $upgrade['code']
        );

        $media = $this->probe($suffix, '/wp-content/uploads/');
        $report->rule(
            'DRL012',
            $media !== null && $media['code'] < 500 ? Status::Pass : Status::Fail,
            $media === null ? 'uploads path did not answer' : 'uploads path answered HTTP ' . $media['code']
        );

        $logs = $this->runner->run(['docker', 'logs', 'wp-backup-verify-web-' . $suffix], null, 30);
        $fatal = preg_match('/PHP Fatal error|Fatal error:/', $logs['stdout'] . $logs['stderr']) === 1;
        $report->rule(
            'DRL013',
            $fatal ? Status::Fail : Status::Pass,
            $fatal ? 'PHP fatal errors in the web container log' : 'no PHP fatal errors in the web container log'
        );

        // The web image has no WP-CLI; the pinned official cli image reads
        // the same extracted copy on the same internal network. It is
        // pulled before the network is created; --pull=never keeps the
        // probe itself off the internet, and a failed pull is UNKNOWN.
        $wpCli = null;
        if ($wpCliPullError === null) {
            // is-installed alone does not load plugins, so a backup whose
            // active plugin throws on load would still PASS. Listing the
            // plugins loads the installation the way WordPress does, so
            // DRL007 only passes when WP-CLI can really read it.
            foreach ([['wp', 'core', 'is-installed'], ['wp', 'plugin', 'list', '--field=name']] as $wpCommand) {
                $wpCli = $this->runner->run(
                    array_merge(
                        ['docker', 'run', '--rm', '--pull=never', '--network', 'wp-backup-verify-' . $suffix,
                            '--volumes-from', 'wp-backup-verify-web-' . $suffix, self::WP_CLI_IMAGE],
                        $wpCommand,
                    ),
                    null,
                    300,
                );
                if ($wpCli['exitCode'] !== 0) {
                    break;
                }
            }
        }
        $outcome = self::wpCliOutcome($wpCliPullError, $wpCli);
        $report->rule('DRL007', $outcome['status'], $outcome['detail']);

        $report->rule(
            'DRL015',
            $homeOk && !$fatal ? Status::Pass : Status::Fail,
            $homeOk && !$fatal ? 'active plugins loaded without a fatal error' : 'plugin loading could not be proven'
        );
        $themeRendered = $home !== null && $home['themeAsset'];
        $report->rule(
            'DRL016',
            $themeRendered ? Status::Pass : Status::Unknown,
            $themeRendered ? 'homepage references the active theme assets'
                : 'homepage does not reference theme assets; rendering is unproven'
        );

        $egress = $this->runner->run(
            ['docker', 'exec', 'wp-backup-verify-web-' . $suffix, 'php', '-r',
                '$c=stream_context_create(["http"=>["timeout"=>3]]);'
                . 'echo @file_get_contents("http://example.com/",false,$c)===false?"blocked":"open";'],
            null,
            20,
        );
        $blocked = trim($egress['stdout']) === 'blocked';
        $report->rule(
            'DRL017',
            $blocked ? Status::Pass : Status::Fail,
            $blocked ? 'web container cannot reach the internet' : 'web container reached the internet'
        );
    }

    /** @return array{code: int, bytes: int, dbError: bool, loginForm: bool, themeAsset: bool, headers: string}|null */
    private function probe(string $suffix, string $path): ?array
    {
        $script = '$c=stream_context_create(["http"=>["timeout"=>5,"ignore_errors"=>true,"follow_location"=>0]]);'
            . '$b=@file_get_contents("http://127.0.0.1' . $path . '",false,$c);'
            . 'if($b===false){exit(1);}'
            . '$s=$http_response_header[0]??"";preg_match("#HTTP/\\S+ (\\d+)#",$s,$m);'
            . 'echo ($m[1]??"0")," ",strlen($b)," ",'
            . '(str_contains($b,"Error establishing a database connection")?"1":"0")," ",'
            . '(str_contains($b,"user_login")?"1":"0")," ",'
            . '(str_contains($b,"wp-content/themes/")?"1":"0")," ",'
            . 'base64_encode(implode(" | ", $http_response_header ?? []));';
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $result = $this->runner->run(
                ['docker', 'exec', 'wp-backup-verify-web-' . $suffix, 'php', '-r', $script],
                null,
                15,
            );
            if ($result['exitCode'] === 0
                && preg_match('/^(\d+) (\d+) ([01]) ([01]) ([01]) ([A-Za-z0-9+\/=]*)$/', trim($result['stdout']), $m) === 1) {
                return ['code' => (int) $m[1], 'bytes' => (int) $m[2], 'dbError' => $m[3] === '1',
                    'loginForm' => $m[4] === '1', 'themeAsset' => $m[5] === '1',
                    'headers' => (string) base64_decode($m[6], true)];
            }
            sleep(2);
        }

        return null;
    }

    private function extractSet(UpdraftPlusSet $set, string $workDir): int
    {
        $extracted = 0;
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
                    if (!is_dir($folder) && !mkdir($folder, 0755, true)) {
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
                    $extracted++;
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

        return $extracted;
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
        define('WP_HOME', 'http://127.0.0.1');
        define('WP_SITEURL', 'http://127.0.0.1');
        define('DISABLE_WP_CRON', true);
        define('WP_HTTP_BLOCK_EXTERNAL', true);
        $table_prefix = 'wp_';
        if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
        require_once ABSPATH . 'wp-settings.php';
        PHP;
        $config = str_replace('DB_HOST_PLACEHOLDER', 'wp-backup-verify-db-' . $suffix, $config);
        if (!is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }
        file_put_contents($workDir . '/wp-config.php', $config);
        // Silence mail inside the drill: a must-use plugin that drops it.
        $muDir = $workDir . '/wp-content/mu-plugins';
        if (!is_dir($muDir)) {
            mkdir($muDir, 0755, true);
        }
        file_put_contents(
            $muDir . '/wp-backup-verify-drill.php',
            "<?php\nadd_filter('pre_wp_mail', '__return_false');\n",
        );
    }

    private function importDatabase(string $suffix, string $workDir): ?string
    {
        $import = $this->runner->run(
            ['docker', 'exec', '-i', 'wp-backup-verify-db-' . $suffix, 'sh', '-c',
                'exec "$(command -v mysql || command -v mariadb)" -pdrill-only wordpress'],
            $workDir . '/database.sql',
            900,
        );

        return $import['exitCode'] === 0 ? null : 'MySQL rejected the dump: ' . trim(substr($import['stderr'], 0, 500));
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
