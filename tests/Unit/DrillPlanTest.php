<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Drill\DockerDrill;
use Oyensce\WpBackupVerify\Drill\ProcessRunner;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class DrillPlanTest extends TestCase
{
    public function testPlanUsesInternalNetworkAndPublishesNoPort(): void
    {
        $plan = DockerDrill::plan('abc123', '/tmp/drill-work');
        $flat = implode(' ', array_map(static fn(array $command): string => implode(' ', $command), $plan));

        self::assertStringContainsString('network create --internal', $flat);
        // Internal network: no port is published to the host at all.
        self::assertStringNotContainsString(' -p ', ' ' . $flat . ' ');
        self::assertStringNotContainsString('--privileged', $flat);
        self::assertStringNotContainsString('/var/run/docker.sock', $flat);
        self::assertStringNotContainsString('-v /:', $flat);
    }

    public function testPlanSupportsMariaDbImage(): void
    {
        $plan = DockerDrill::plan('abc123', '/tmp/drill-work', 'mariadb:11.4');
        $flat = implode(' ', array_map(static fn(array $command): string => implode(' ', $command), $plan));
        self::assertStringContainsString('mariadb:11.4', $flat);
        self::assertStringContainsString('MARIADB_ROOT_PASSWORD', $flat);
    }

    public function testDrillWithoutDockerIsUnknown(): void
    {
        $folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
        FixtureBuilder::healthySet($folder);
        $runner = new class implements ProcessRunner {
            public function run(array $command, ?string $stdinFile = null, int $timeoutSeconds = 600): array
            {
                return ['exitCode' => 127, 'stdout' => '', 'stderr' => 'docker: not found'];
            }
        };
        try {
            $report = (new DockerDrill($runner))->drill($folder);
            self::assertSame(Status::Unknown, $report->status());
        } finally {
            foreach (scandir($folder) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    unlink($folder . '/' . $name);
                }
            }
            rmdir($folder);
        }
    }

    public function testPlanPullsPinnedWpCliImage(): void
    {
        $plan = DockerDrill::plan('abc123', '/tmp/drill-work');
        self::assertContains(['docker', 'pull', DockerDrill::WP_CLI_IMAGE], $plan);
        self::assertSame('wordpress:cli-3.0.1-php8.3', DockerDrill::WP_CLI_IMAGE);
        // The unpinned tag must not come back.
        self::assertNotContains(['docker', 'pull', 'wordpress:cli'], $plan);
    }

    public function testWpCliOutcomePassFailAndUnknown(): void
    {
        $pass = DockerDrill::wpCliOutcome(null, ['exitCode' => 0, 'stdout' => '', 'stderr' => '']);
        self::assertSame(Status::Pass, $pass['status']);
        self::assertStringContainsString(DockerDrill::WP_CLI_IMAGE, $pass['detail']);

        $fail = DockerDrill::wpCliOutcome(null, [
            'exitCode' => 1, 'stdout' => '', 'stderr' => 'Error: dummy broken plugin',
        ]);
        self::assertSame(Status::Fail, $fail['status']);
        self::assertStringContainsString('dummy broken plugin', $fail['detail']);

        $pull = DockerDrill::wpCliOutcome('manifest unknown', null);
        self::assertSame(Status::Unknown, $pull['status']);
        self::assertStringContainsString(DockerDrill::WP_CLI_IMAGE, $pull['detail']);
        self::assertStringContainsString('could not be pulled', $pull['detail']);
        self::assertStringContainsString('manifest unknown', $pull['detail']);

        $missing = DockerDrill::wpCliOutcome(null, [
            'exitCode' => 125, 'stdout' => '',
            'stderr' => 'Unable to find image \'' . DockerDrill::WP_CLI_IMAGE . '\' locally',
        ]);
        self::assertSame(Status::Unknown, $missing['status']);
        self::assertStringContainsString(DockerDrill::WP_CLI_IMAGE, $missing['detail']);
    }

    public function testDrillWpCliPassAndFail(): void
    {
        [$passReport, $passCommands] = $this->fakeDrill(0, 0);
        self::assertSame(Status::Pass, $this->ruleStatus($passReport, 'DRL007'));
        $wpCliRuns = array_values(array_filter(
            $passCommands,
            static fn(array $command): bool => in_array('is-installed', $command, true),
        ));
        self::assertCount(1, $wpCliRuns);
        self::assertContains(DockerDrill::WP_CLI_IMAGE, $wpCliRuns[0]);
        self::assertContains('--pull=never', $wpCliRuns[0]);
        self::assertContains('--network', $wpCliRuns[0]);
        // is-installed alone does not load plugins; listing them does.
        $pluginRuns = array_values(array_filter(
            $passCommands,
            static fn(array $command): bool => in_array('plugin', $command, true)
                && in_array('list', $command, true),
        ));
        self::assertCount(1, $pluginRuns);
        self::assertContains(DockerDrill::WP_CLI_IMAGE, $pluginRuns[0]);
        self::assertContains('--pull=never', $pluginRuns[0]);

        [$failReport] = $this->fakeDrill(0, 1);
        self::assertSame(Status::Fail, $this->ruleStatus($failReport, 'DRL007'));
    }

    public function testDrillWpCliPullFailureIsUnknownAndDoesNotAbort(): void
    {
        [$report, $commands] = $this->fakeDrill(1, 0);
        // The drill itself still ran and proved the restore.
        self::assertSame(Status::Pass, $this->ruleStatus($report, 'DRL001'));
        self::assertSame(Status::Pass, $this->ruleStatus($report, 'DRL004'));
        self::assertSame(Status::Unknown, $this->ruleStatus($report, 'DRL007'));
        foreach ($report->checks as $check) {
            if ($check['id'] === 'DRL007') {
                self::assertStringContainsString(DockerDrill::WP_CLI_IMAGE, $check['detail']);
                self::assertStringContainsString('could not be pulled', $check['detail']);
            }
        }
        // WP-CLI is never run when its image could not be pulled.
        foreach ($commands as $command) {
            self::assertNotContains('is-installed', $command);
            if (($command[1] ?? '') === 'run') {
                self::assertNotContains(DockerDrill::WP_CLI_IMAGE, $command);
            }
        }
    }

    public function testBrokenInstallationSetVerifiesButIsForDrillFailure(): void
    {
        $folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
        FixtureBuilder::brokenInstallationSet($folder);
        try {
            // Verify cannot see the runtime failure, so the drill is not
            // skipped and DRL007 is the rule that must catch it in CI.
            self::assertSame(Status::Pass, (new Verifier())->verifyFolder($folder)->status());
        } finally {
            $this->removeFolder($folder);
        }
    }

    /**
     * Run a whole drill against a fake Docker that succeeds at everything
     * except the WP-CLI pull or run exit code given.
     *
     * @return array{0: CheckReport, 1: list<list<string>>}
     */
    private function fakeDrill(int $wpCliPullExit, int $wpCliRunExit): array
    {
        $folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
        FixtureBuilder::healthySet($folder);
        $runner = new class ($wpCliPullExit, $wpCliRunExit) implements ProcessRunner {
            /** @var list<list<string>> */
            public array $commands = [];

            public function __construct(
                private readonly int $wpCliPullExit,
                private readonly int $wpCliRunExit,
            ) {}

            public function run(array $command, ?string $stdinFile = null, int $timeoutSeconds = 600): array
            {
                $this->commands[] = $command;
                $flat = implode(' ', $command);
                if ($command === ['docker', 'pull', DockerDrill::WP_CLI_IMAGE]) {
                    return ['exitCode' => $this->wpCliPullExit, 'stdout' => '',
                        'stderr' => $this->wpCliPullExit === 0 ? '' : 'manifest unknown'];
                }
                if (in_array('is-installed', $command, true) || in_array('plugin', $command, true)) {
                    return ['exitCode' => $this->wpCliRunExit, 'stdout' => '',
                        'stderr' => $this->wpCliRunExit === 0 ? '' : 'Error: dummy broken plugin'];
                }
                if (str_contains($flat, 'COUNT(*)')) {
                    return ['exitCode' => 0, 'stdout' => "12\n", 'stderr' => ''];
                }
                if (str_contains($flat, 'example.com')) {
                    return ['exitCode' => 0, 'stdout' => 'blocked', 'stderr' => ''];
                }
                if (str_contains($flat, '127.0.0.1')) {
                    return ['exitCode' => 0,
                        'stdout' => '200 123 0 1 1 ' . base64_encode('HTTP/1.1 200 OK'),
                        'stderr' => ''];
                }

                return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            }
        };
        try {
            $report = (new DockerDrill($runner))->drill($folder);

            return [$report, $runner->commands];
        } finally {
            $this->removeFolder($folder);
        }
    }

    private function ruleStatus(CheckReport $report, string $ruleId): ?Status
    {
        foreach ($report->checks as $check) {
            if ($check['id'] === $ruleId) {
                return $check['status'];
            }
        }

        return null;
    }

    private function removeFolder(string $folder): void
    {
        foreach (scandir($folder) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($folder . '/' . $name);
            }
        }
        rmdir($folder);
    }
}
