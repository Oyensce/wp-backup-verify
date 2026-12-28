<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Report\JsonReporter;
use Oyensce\WpBackupVerify\Report\TextReporter;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class VerifierTest extends TestCase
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

    public function testHealthySetPassesWithoutSecretsInReport(): void
    {
        FixtureBuilder::healthySet($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);

        self::assertSame(Status::Pass, $report->status());
        $text = (new TextReporter())->render($report, 'verify');
        $json = (new JsonReporter())->render($report, 'verify');
        foreach ([$text, $json] as $output) {
            self::assertStringNotContainsString('dummy-secret-value', $output);
            self::assertStringNotContainsString('dummyhashnotreal', $output);
            self::assertStringNotContainsString('dummy-admin', $output);
        }
        self::assertStringContainsString('does not prove a restore will succeed', $text);
    }

    public function testTruncatedArchiveFails(): void
    {
        FixtureBuilder::truncatedArchiveSet($this->folder);
        self::assertSame(Status::Fail, (new Verifier())->verifyFolder($this->folder)->status());
    }

    public function testMissingPartFails(): void
    {
        FixtureBuilder::missingPartSet($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $report->status());
        self::assertStringContainsString('uploads', (new TextReporter())->render($report, 'verify'));
    }

    public function testTruncatedSqlFails(): void
    {
        FixtureBuilder::truncatedSqlSet($this->folder);
        self::assertSame(Status::Fail, (new Verifier())->verifyFolder($this->folder)->status());
    }

    public function testDangerousPathFails(): void
    {
        FixtureBuilder::dangerousPathSet($this->folder);
        self::assertSame(Status::Fail, (new Verifier())->verifyFolder($this->folder)->status());
    }

    public function testSymlinkEntryFails(): void
    {
        FixtureBuilder::symlinkSet($this->folder);
        self::assertSame(Status::Fail, (new Verifier())->verifyFolder($this->folder)->status());
    }

    public function testEncryptedArchiveIsUnknownNotPass(): void
    {
        try {
            FixtureBuilder::encryptedSet($this->folder);
        } catch (\RuntimeException $e) {
            self::markTestSkipped($e->getMessage());
        }
        $status = (new Verifier())->verifyFolder($this->folder)->status();
        self::assertNotSame(Status::Pass, $status);
        self::assertSame(Status::Unknown, $status);
    }

    public function testForeignFormatIsUnknown(): void
    {
        FixtureBuilder::foreignFormatFolder($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Unknown, $report->status());
        self::assertStringContainsString('another backup format', (new TextReporter())->render($report, 'verify'));
    }
}
