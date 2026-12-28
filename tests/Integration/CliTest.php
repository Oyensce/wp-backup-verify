<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Integration;

use Oyensce\WpBackupVerify\Cli\Application;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->folder)) {
            return;
        }
        foreach (scandir($this->folder) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($this->folder . '/' . $name);
            }
        }
        rmdir($this->folder);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runCli(array $arguments): array
    {
        $stdout = fopen('php://temp', 'r+b');
        $stderr = fopen('php://temp', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $exitCode = (new Application(programName: 'php wp-backup-verify.phar'))->run($arguments, $stdout, $stderr);
        rewind($stdout);
        rewind($stderr);

        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    public function testExitCodes(): void
    {
        FixtureBuilder::healthySet($this->folder);
        [$code, $out] = $this->runCli(['verify', $this->folder]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Result: PASS', $out);

        [$code, $out] = $this->runCli(['verify', $this->folder, '--json']);
        self::assertSame(0, $code);
        $decoded = json_decode($out, true);
        self::assertIsArray($decoded);
        self::assertSame('PASS', $decoded['status']);

        FixtureBuilder::truncatedSqlSet($this->folder);
        [$code] = $this->runCli(['verify', $this->folder]);
        self::assertSame(1, $code);

        [$code] = $this->runCli(['verify']);
        self::assertSame(2, $code);

        FixtureBuilder::foreignFormatFolder($this->folder);
        // Remove the UpdraftPlus set so only the foreign format remains.
        foreach (glob($this->folder . '/backup_*') ?: [] as $file) {
            unlink($file);
        }
        [$code, $out] = $this->runCli(['verify', $this->folder]);
        self::assertSame(3, $code);
        self::assertStringContainsString('UNKNOWN', $out);
    }

    public function testHelpNamesPhar(): void
    {
        [$code, $out] = $this->runCli(['--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('php wp-backup-verify.phar verify', $out);
        self::assertStringNotContainsString('bin/wp-backup-verify', $out);
    }
}
