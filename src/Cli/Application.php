<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Cli;

use Oyensce\WpBackupVerify\Config\ConfigFile;
use Oyensce\WpBackupVerify\Discovery\SetDiscovery;
use Oyensce\WpBackupVerify\Drill\DockerDrill;
use Oyensce\WpBackupVerify\Engine\Severity;
use Oyensce\WpBackupVerify\Report\HtmlReporter;
use Oyensce\WpBackupVerify\Report\JsonReporter;
use Oyensce\WpBackupVerify\Report\JunitReporter;
use Oyensce\WpBackupVerify\Report\TextReporter;
use Oyensce\WpBackupVerify\Rule\Catalog;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;

final class Application
{
    public const VERSION = '0.3.0';

    public function __construct(
        private readonly ?string $programName = null,
    ) {}

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $command = $arguments[0] ?? null;
        if ($command === '--help' || $command === '-h' || $command === 'help') {
            fwrite($stdout, $this->helpText());

            return 0;
        }
        if ($command === '--version' || $command === '-V') {
            fwrite($stdout, 'wp-backup-verify ' . self::VERSION . "\n");

            return 0;
        }
        $rest = array_slice($arguments, 1);
        return match ($command) {
            'verify', 'drill', 'report' => $this->verifyOrDrill($command, $rest, $stdout, $stderr),
            'compare' => $this->compare($rest, $stdout, $stderr),
            'doctor' => $this->doctor($stdout),
            'list' => $this->listSets($rest, $stdout, $stderr),
            'inspect' => $this->inspect($rest, $stdout, $stderr),
            'rules' => $this->rules($rest, $stdout, $stderr),
            'explain' => $this->explain($rest, $stdout, $stderr),
            default => $this->badInput($stderr, 'give a command: verify, drill, compare, report, doctor, list, inspect, rules, or explain. Run with --help for usage.'),
        };
    }

    /**
     * @param list<string> $arguments
     * @param resource $stderr
     * @return array{folder: ?string, format: string, options: array<string, mixed>}|null null on bad input
     */
    private function parseFolderOptions(array $arguments, mixed $stderr): ?array
    {
        $folder = null;
        $format = 'text';
        $options = [];
        foreach ($arguments as $argument) {
            if ($argument === '--json') {
                $format = 'json';
            } elseif (str_starts_with($argument, '--format=')) {
                $format = substr($argument, 9);
                if (!in_array($format, ['text', 'json', 'html', 'junit'], true)) {
                    fwrite($stderr, "Error: --format must be text, json, html, or junit.\n");

                    return null;
                }
            } elseif (str_starts_with($argument, '--profile=')) {
                $profile = substr($argument, 10);
                if (!in_array($profile, ['quick', 'standard', 'deep'], true)) {
                    fwrite($stderr, "Error: --profile must be quick, standard, or deep.\n");

                    return null;
                }
                $options['profile'] = $profile;
            } elseif (str_starts_with($argument, '--only=')) {
                $options['only'] = explode(',', substr($argument, 7));
            } elseif (str_starts_with($argument, '--skip=')) {
                $options['skip'] = explode(',', substr($argument, 7));
            } elseif (str_starts_with($argument, '--output=')) {
                $options['output'] = substr($argument, 9);
            } elseif (str_starts_with($argument, '--config=')) {
                $options['configPath'] = substr($argument, 9);
            } elseif (str_starts_with($argument, '--password-file=')) {
                $options['passwordPath'] = substr($argument, 16);
            } elseif (str_starts_with($argument, '--fail-on=')) {
                $options['failOn'] = substr($argument, 10);
            } elseif ($argument === '--quiet') {
                $options['quiet'] = true;
            } elseif ($argument === '--no-color') {
                $options['noColor'] = true;
            } elseif (str_starts_with($argument, '--max-size=')) {
                $options['maxSizeBytes'] = self::parseSize(substr($argument, 11));
                if ($options['maxSizeBytes'] === null) {
                    fwrite($stderr, "Error: --max-size needs a size such as 500M or 2G.\n");

                    return null;
                }
            } elseif (str_starts_with($argument, '--')) {
                fwrite($stderr, "Error: unknown option {$argument}. Run with --help for usage.\n");

                return null;
            } elseif ($folder === null) {
                $folder = $argument;
            } else {
                fwrite($stderr, "Error: give one backup folder only.\n");

                return null;
            }
        }
        if ($folder === null) {
            fwrite($stderr, 'Error: give the folder holding the backup set, for example: '
                . $this->programName() . " verify ./backups\n");

            return null;
        }
        if (!is_dir($folder)) {
            fwrite($stderr, $this->folderProblem($folder));

            return null;
        }

        return ['folder' => $folder, 'format' => $format, 'options' => $options];
    }

    private function folderProblem(string $folder): string
    {
        return file_exists($folder)
            ? 'Error: ' . $folder . " is not a folder. Give the folder holding the backup set.\n"
            : 'Error: ' . $folder . " does not exist. Give the folder holding the backup set.\n";
    }

    private static function parseSize(string $value): ?int
    {
        if (preg_match('/^(\d+)([KMG]?)$/i', trim($value), $m) !== 1) {
            return null;
        }
        $factor = match (strtoupper($m[2])) {
            'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1,
        };

        return (int) $m[1] * $factor;
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function verifyOrDrill(string $command, array $arguments, mixed $stdout, mixed $stderr): int
    {
        $parsed = $this->parseFolderOptions($arguments, $stderr);
        if ($parsed === null || $parsed['folder'] === null) {
            return 2;
        }
        $folder = $parsed['folder'];
        $options = $this->resolveOptions($parsed['options'], $stderr);
        if ($options === null) {
            return 2;
        }
        $format = $parsed['format'];
        if ($command === 'report' && $format === 'text') {
            $format = 'html';
        }
        $verifier = new Verifier($options);
        if ($command === 'drill') {
            // Drill never runs on a set that verify already condemns.
            $verifyReport = $verifier->verifyFolder($folder);
            if ($verifyReport->status() === Status::Fail) {
                $this->emit($verifyReport, 'verify', $format, $options, $stdout, $stderr);
                fwrite($stderr, "Drill skipped: the set failed verification.\n");

                return 1;
            }
            $report = (new DockerDrill())->drill($folder);
            $level = 'drill';
        } else {
            $report = $verifier->verifyFolder($folder);
            $level = 'verify';
        }
        $failOn = $options['failOn'] ?? null;
        if (is_string($failOn)) {
            $report->failOn = Severity::tryFrom($failOn) ?? Severity::Warning;
        }
        $this->emit($report, $level, $format, $options, $stdout, $stderr);

        return self::exitCode($report);
    }

    /**
     * Merge config file and password file into verifier options.
     *
     * @param array<string, mixed> $options
     * @param resource $stderr
     * @return array<string, mixed>|null
     */
    private function resolveOptions(array $options, mixed $stderr): ?array
    {
        $config = [];
        if (isset($options['configPath']) && is_string($options['configPath'])) {
            try {
                $config = ConfigFile::load($options['configPath']);
            } catch (\RuntimeException $e) {
                fwrite($stderr, 'Error: ' . $e->getMessage() . "\n");

                return null;
            }
        }
        foreach (['profile', 'only', 'skip', 'failOn', 'maxSizeBytes'] as $key) {
            if (!isset($options[$key]) && isset($config[$key])) {
                $options[$key] = $config[$key];
            }
        }
        $options['config'] = $config;
        if (isset($options['passwordPath']) && is_string($options['passwordPath'])) {
            $password = file_get_contents($options['passwordPath']);
            if ($password === false) {
                fwrite($stderr, "Error: cannot read the password file.\n");

                return null;
            }
            // The password itself is never printed or stored in a report.
            $options['password'] = rtrim($password, "\r\n");
        }
        $failOn = $options['failOn'] ?? null;
        if ($failOn !== null && (!is_string($failOn) || Severity::tryFrom($failOn) === null)) {
            fwrite($stderr, "Error: --fail-on must be critical, warning, or info.\n");

            return null;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $options
     * @param resource $stdout
     * @param resource $stderr
     */
    private function emit(CheckReport $report, string $level, string $format, array $options, mixed $stdout, mixed $stderr): void
    {
        $rendered = $this->render($report, $level, $format);
        $output = $options['output'] ?? null;
        if (is_string($output) && $output !== '') {
            if (file_put_contents($output, $rendered) === false) {
                fwrite($stderr, 'Error: cannot write the report to ' . $output . "\n");

                return;
            }
            fwrite($stdout, 'Report written to ' . $output . ' (Result: ' . $report->status()->value . ")\n");

            return;
        }
        if (($options['quiet'] ?? false) === true && $format === 'text') {
            fwrite($stdout, 'Result: ' . $report->status()->value . "\n");

            return;
        }
        fwrite($stdout, $rendered);
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function compare(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $folders = array_values(array_filter(
            $arguments,
            static fn(string $argument): bool => !str_starts_with($argument, '--')
        ));
        if (count($folders) !== 2) {
            return $this->badInput($stderr, 'compare needs two backup folders.');
        }
        foreach ($folders as $folder) {
            if (!is_dir($folder)) {
                fwrite($stderr, $this->folderProblem($folder));

                return 2;
            }
        }
        $discovery = new SetDiscovery();
        $lines = [];
        $exit = 0;
        $summaries = [];
        foreach ($folders as $folder) {
            $scan = $discovery->scan($folder);
            $set = $scan['sets'] === [] ? null : $scan['sets'][array_key_last($scan['sets'])];
            $report = (new Verifier())->verifyFolder($folder);
            $summaries[] = ['folder' => $folder, 'set' => $set, 'report' => $report];
            $code = self::exitCode($report);
            if ($code === 1 || ($code === 3 && $exit === 0)) {
                $exit = $code;
            }
        }
        foreach ($summaries as $summary) {
            $set = $summary['set'];
            $lines[] = $summary['folder'] . ': ' . ($set === null ? 'no set found'
                : $set->prefix . ', ' . number_format($set->totalBytes() / 1048576, 2) . ' MiB, components '
                    . implode(', ', array_keys($set->parts)))
                . ', verify ' . $summary['report']->status()->value;
        }
        [$first, $second] = $summaries;
        if ($first['set'] !== null && $second['set'] !== null) {
            $delta = $second['set']->totalBytes() - $first['set']->totalBytes();
            $lines[] = 'Size change: ' . ($delta >= 0 ? '+' : '') . number_format($delta / 1048576, 2) . ' MiB';
            $onlyFirst = array_diff(array_keys($first['set']->parts), array_keys($second['set']->parts));
            $onlySecond = array_diff(array_keys($second['set']->parts), array_keys($first['set']->parts));
            if ($onlyFirst !== []) {
                $lines[] = 'Components only in the first: ' . implode(', ', $onlyFirst);
            }
            if ($onlySecond !== []) {
                $lines[] = 'Components only in the second: ' . implode(', ', $onlySecond);
            }
        }
        fwrite($stdout, implode("\n", $lines) . "\n");

        return $exit;
    }

    /** @param resource $stdout */
    private function doctor(mixed $stdout): int
    {
        $lines = ['wp-backup-verify doctor'];
        $lines[] = 'PHP ' . PHP_VERSION . ' (needs 8.3+)';
        foreach (['json', 'zlib', 'zip'] as $extension) {
            $lines[] = 'ext-' . $extension . ': ' . (extension_loaded($extension) ? 'loaded' : 'missing'
                . ($extension === 'zip' ? ' (only needed to test archive passwords)' : ' (required)'));
        }
        $docker = (new \Oyensce\WpBackupVerify\Drill\SystemProcessRunner())->run(['docker', '--version'], null, 10);
        $lines[] = 'Docker: ' . ($docker['exitCode'] === 0 ? trim($docker['stdout']) : 'not available (drill will report UNKNOWN)');
        $lines[] = 'Memory limit: ' . (string) ini_get('memory_limit');
        $lines[] = 'Temp folder writable: ' . (is_writable(sys_get_temp_dir()) ? 'yes' : 'no');
        fwrite($stdout, implode("\n", $lines) . "\n");

        return 0;
    }

    private static function exitCode(CheckReport $report): int
    {
        return match ($report->status()) {
            Status::Pass => 0,
            Status::Fail => 1,
            Status::Unknown => 3,
        };
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function listSets(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $parsed = $this->parseFolderOptions($arguments, $stderr);
        if ($parsed === null || $parsed['folder'] === null) {
            return 2;
        }
        $scan = (new SetDiscovery())->scan($parsed['folder']);
        if ($scan['sets'] === []) {
            fwrite($stdout, "No UpdraftPlus backup sets found.\n");
            foreach ($scan['foreignFiles'] as $name) {
                fwrite($stdout, 'Other format: ' . $name . " (UNKNOWN)\n");
            }

            return 3;
        }
        foreach ($scan['sets'] as $set) {
            fwrite($stdout, $set->prefix . '  ' . number_format($set->totalBytes() / 1048576, 2)
                . ' MiB  components: ' . implode(', ', array_keys($set->parts)) . "\n");
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function inspect(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $parsed = $this->parseFolderOptions($arguments, $stderr);
        if ($parsed === null || $parsed['folder'] === null) {
            return 2;
        }
        $scan = (new SetDiscovery())->scan($parsed['folder']);
        $set = $scan['sets'] === [] ? null : $scan['sets'][array_key_last($scan['sets'])];
        if ($set === null) {
            fwrite($stdout, "No UpdraftPlus backup set found; format UNKNOWN.\n");

            return 3;
        }
        fwrite($stdout, 'Set: ' . $set->prefix . "\n");
        foreach ($set->parts as $component => $files) {
            foreach ($files as $file) {
                fwrite($stdout, '  ' . $component . ': ' . basename($file) . ' ('
                    . number_format((int) filesize($file) / 1048576, 2) . " MiB)\n");
            }
        }
        fwrite($stdout, 'Inspect reads names and sizes only; run verify for damage checks.' . "\n");

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function rules(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $domain = isset($arguments[0]) ? strtoupper($arguments[0]) : null;
        if ($domain !== null && !in_array($domain, ['SET', 'ARC', 'SEC', 'SQL', 'FILE', 'ENV', 'DRL'], true)) {
            return $this->badInput($stderr, 'give a rule group: SET, ARC, SEC, SQL, FILE, ENV, or DRL. Run rules to list every rule.');
        }
        foreach (Catalog::all() as $rule) {
            if ($domain !== null && $rule->domain !== $domain) {
                continue;
            }
            fwrite($stdout, $rule->id . '  ' . $rule->severity->value . '  '
                . ($rule->implemented ? 'implemented' : 'not yet     ') . '  ' . $rule->title . "\n");
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param resource $stdout
     * @param resource $stderr
     */
    private function explain(array $arguments, mixed $stdout, mixed $stderr): int
    {
        $id = $arguments[0] ?? null;
        $rule = $id === null ? null : Catalog::find($id);
        if ($rule === null) {
            return $this->badInput($stderr, 'give a rule ID such as SET001. Run rules to list them.');
        }
        fwrite($stdout, $rule->id . ' ' . $rule->title . "\n"
            . 'Severity: ' . $rule->severity->value . "\n"
            . 'Status: ' . ($rule->implemented ? 'implemented' : 'not implemented yet') . "\n\n"
            . $rule->explanation . "\n\nFix: " . $rule->remedy . "\n");

        return 0;
    }

    /** @param resource $stderr */
    private function badInput(mixed $stderr, string $message): int
    {
        fwrite($stderr, 'Error: ' . $message . "\n");

        return 2;
    }

    private function render(CheckReport $report, string $level, string $format): string
    {
        return match ($format) {
            'json' => (new JsonReporter())->render($report, $level),
            'html' => (new HtmlReporter())->render($report, $level),
            'junit' => (new JunitReporter())->render($report, $level),
            default => (new TextReporter())->render($report, $level),
        };
    }

    private function programName(): string
    {
        if ($this->programName !== null) {
            return $this->programName;
        }

        return class_exists(\Phar::class, false) && \Phar::running(false) !== ''
            ? 'php wp-backup-verify.phar'
            : 'php bin/wp-backup-verify';
    }

    private function helpText(): string
    {
        $program = $this->programName();

        return <<<TEXT
        wp-backup-verify checks whether a WordPress backup is complete and undamaged,
        without restoring it over a live site.

        Usage:
          {$program} verify <backup-folder> [--json]
          {$program} drill <backup-folder> [--json]
          {$program} compare <folder-a> <folder-b>
          {$program} report <backup-folder> [--output=report.html]
          {$program} doctor
          {$program} list <backup-folder>
          {$program} inspect <backup-folder>
          {$program} rules [SET|ARC|SEC|SQL|FILE|ENV|DRL]
          {$program} explain <RULE-ID>

        Commands:
          verify   Read the backup set only, rule by rule. A PASS means complete
                   and undamaged as far as reading can tell. It does not prove
                   a restore will succeed.
          drill    Restore the set into throwaway Docker containers with no
                   internet, import the database, and check the site answers.
                   Containers and the extracted copy are deleted afterwards.
          compare  Compare two backup folders: size, components, verify status.
          report   Verify and write an HTML report (or --format=json|junit).
          doctor   Check this machine: PHP, extensions, Docker.
          list     Show the backup sets in a folder.
          inspect  Show one set's components and sizes without damage checks.
          rules    List every rule, implemented or not.
          explain  Explain one rule and how to fix what it finds.

        Options:
          --json               Machine-readable report.
          --format=text|json|html|junit
          --output=<file>      Write the report to a file.
          --config=<file>      JSON config: profile, rules, target environment.
          --password-file=<f>  File holding the archive password.
          --fail-on=critical|warning|info
          --quiet              Print only the result line.
          --no-color           Accepted; output never uses color.
          --profile=quick|standard|deep
          --only=SET,ARC001    Run only these rules or domains.
          --skip=SET009        Skip these rules or domains.
          --max-size=2G        Fail files larger than this.
          --help               Show this help.
          --version            Show the version.

        Supported format: UpdraftPlus backup sets. Other formats report UNKNOWN.

        Exit codes: 0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN.

        TEXT;
    }
}
