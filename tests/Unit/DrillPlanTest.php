<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Drill\DockerDrill;
use Oyensce\WpBackupVerify\Drill\ProcessRunner;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\Status;
use PHPUnit\Framework\TestCase;

final class DrillPlanTest extends TestCase
{
    public function testPlanUsesInternalNetworkAndLocalhostOnly(): void
    {
        $plan = DockerDrill::plan('abc123', '/tmp/drill-work');
        $flat = implode(' ', array_map(static fn(array $command): string => implode(' ', $command), $plan));

        self::assertStringContainsString('network create --internal', $flat);
        self::assertStringContainsString('127.0.0.1::80', $flat);
        self::assertStringNotContainsString('--privileged', $flat);
        self::assertStringNotContainsString('/var/run/docker.sock', $flat);
        self::assertStringNotContainsString('-v /:', $flat);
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
}
