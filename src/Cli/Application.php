<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Cli;

use Oyensce\WpBackupVerify\Drill\DockerDrill;
use Oyensce\WpBackupVerify\Report\JsonReporter;
use Oyensce\WpBackupVerify\Report\TextReporter;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;

final class Application
{
    public const VERSION = '0.1.0';

    public function __construct(
        private readonly Verifier $verifier = new Verifier(),
        private readonly DockerDrill $drill = new DockerDrill(),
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
        if ($command !== 'verify' && $command !== 'drill') {
            fwrite($stderr, "Error: give a command, verify or drill. Run with --help for usage.\n");

            return 2;
        }
        $folder = null;
        $format = 'text';
        foreach (array_slice($arguments, 1) as $argument) {
            if ($argument === '--json') {
                $format = 'json';
            } elseif (str_starts_with($argument, '--format=')) {
                $format = substr($argument, 9);
                if ($format !== 'text' && $format !== 'json') {
                    fwrite($stderr, "Error: --format must be text or json.\n");

                    return 2;
                }
            } elseif (str_starts_with($argument, '--')) {
                fwrite($stderr, "Error: unknown option {$argument}. Run with --help for usage.\n");

                return 2;
            } elseif ($folder === null) {
                $folder = $argument;
            } else {
                fwrite($stderr, "Error: give one backup folder only.\n");

                return 2;
            }
        }
        if ($folder === null || !is_dir($folder)) {
            fwrite($stderr, 'Error: give the folder holding the backup set, for example: '
                . $this->programName() . " verify ./backups\n");

            return 2;
        }

        // Drill never runs on a set that verify already condemns.
        if ($command === 'drill') {
            $verifyReport = $this->verifier->verifyFolder($folder);
            if ($verifyReport->status() === Status::Fail) {
                fwrite($stdout, $this->render($verifyReport, 'verify', $format));
                fwrite($stderr, "Drill skipped: the set failed verification.\n");

                return 1;
            }
            $report = $this->drill->drill($folder);
        } else {
            $report = $this->verifier->verifyFolder($folder);
        }
        fwrite($stdout, $this->render($report, $command, $format));

        return match ($report->status()) {
            Status::Pass => 0,
            Status::Fail => 1,
            Status::Unknown => 3,
        };
    }

    private function render(\Oyensce\WpBackupVerify\Verify\CheckReport $report, string $level, string $format): string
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

        Commands:
          verify   Read the backup set only: components, archive damage, split parts,
                   database dump completeness, core tables, wp-config presence.
                   A PASS means complete and undamaged as far as reading can tell.
                   It does not prove a restore will succeed.
          drill    Restore the set into throwaway Docker containers with no internet,
                   import the database, and check the site answers. Containers and
                   the extracted copy are deleted afterwards. Needs Docker.

        Options:
          --json          Machine-readable report.
          --format=text   Same as the default text report.
          --help          Show this help.
          --version       Show the version.

        Supported format: UpdraftPlus backup sets. Other formats report UNKNOWN.

        Exit codes: 0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN.

        TEXT;
    }
}
