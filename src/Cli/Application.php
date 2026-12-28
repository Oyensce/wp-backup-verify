<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Cli;

use Oyensce\WpBackupVerify\Discovery\SetDiscovery;
use Oyensce\WpBackupVerify\Drill\DockerDrill;
use Oyensce\WpBackupVerify\Report\JsonReporter;
use Oyensce\WpBackupVerify\Report\TextReporter;
use Oyensce\WpBackupVerify\Rule\Catalog;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;

final class Application
{
    public const VERSION = '0.1.0';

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
            'verify', 'drill' => $this->verifyOrDrill($command, $rest, $stdout, $stderr),
            'list' => $this->listSets($rest, $stdout, $stderr),
            'inspect' => $this->inspect($rest, $stdout, $stderr),
            'rules' => $this->rules($rest, $stdout),
            'explain' => $this->explain($rest, $stdout, $stderr),
            default => $this->badInput($stderr, 'give a command: verify, drill, list, inspect, rules, or explain. Run with --help for usage.'),
        };
    }

    /**
     * @param list<string> $arguments
     * @param resource $stderr
     * @return array{folder: ?string, format: string, options: array{profile?: string, only?: list<string>, skip?: list<string>, maxSizeBytes?: int, password?: ?string, config?: array<string, mixed>}}|null null on bad input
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
        if ($folder === null || !is_dir($folder)) {
            fwrite($stderr, 'Error: give the folder holding the backup set, for example: '
                . $this->programName() . " verify ./backups\n");

            return null;
        }

        return ['folder' => $folder, 'format' => $format, 'options' => $options];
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
        $verifier = new Verifier($parsed['options']);
        if ($command === 'drill') {
            // Drill never runs on a set that verify already condemns.
            $verifyReport = $verifier->verifyFolder($folder);
            if ($verifyReport->status() === Status::Fail) {
                fwrite($stdout, $this->render($verifyReport, 'verify', $parsed['format']));
                fwrite($stderr, "Drill skipped: the set failed verification.\n");

                return 1;
            }
            $report = (new DockerDrill())->drill($folder);
        } else {
            $report = $verifier->verifyFolder($folder);
        }
        fwrite($stdout, $this->render($report, $command, $parsed['format']));

        return self::exitCode($report);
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
     */
    private function rules(array $arguments, mixed $stdout): int
    {
        $domain = isset($arguments[0]) ? strtoupper($arguments[0]) : null;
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
        return $format === 'json'
            ? (new JsonReporter())->render($report, $level)
            : (new TextReporter())->render($report, $level);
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
          list     Show the backup sets in a folder.
          inspect  Show one set's components and sizes without damage checks.
          rules    List every rule, implemented or not.
          explain  Explain one rule and how to fix what it finds.

        Options:
          --json               Machine-readable report.
          --format=text|json   Report format.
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
