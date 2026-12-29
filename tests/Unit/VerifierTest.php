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

    public function testWpressHealthySetPasses(): void
    {
        FixtureBuilder::wpressSet($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame('all-in-one-wp-migration', $report->format);
        self::assertSame(Status::Pass, $report->status());
    }

    public function testWpressTruncatedArchiveFails(): void
    {
        FixtureBuilder::wpressSet($this->folder);
        $file = $this->folder . '/dummy-site-20260101.wpress';
        $data = (string) file_get_contents($file);
        file_put_contents($file, substr($data, 0, intdiv(strlen($data), 2)));
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $report->status());
    }

    public function testWpressDangerousEntryFails(): void
    {
        FixtureBuilder::wpressSet($this->folder, ['../evil.php' => "<?php // dummy\n"]);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $report->status());
    }

    public function testWpressNotAnArchiveFails(): void
    {
        mkdir($this->folder, 0777, true);
        file_put_contents($this->folder . '/dummy-site.wpress', "not a real wpress archive\n");
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $report->status());
    }
}
