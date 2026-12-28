<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Tests\Fixtures\DamageGenerator;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class FileEnvRulesTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
        DamageGenerator::healthy($this->folder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
    }

    private function finding(CheckReport $report, string $ruleId): ?Status
    {
        foreach ($report->checks as $check) {
            if ($check['id'] === $ruleId) {
                return $check['status'];
            }
        }

        return null;
    }

    /** @param array<string, string> $entries */
    private function replaceZip(string $component, array $entries): void
    {
        $file = $this->folder . '/' . FixtureBuilder::PREFIX . '-' . $component . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    public function testHealthyPassesFileRules(): void
    {
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $report->status());
        for ($i = 1; $i <= 15; $i++) {
            $ruleId = sprintf('FILE%03d', $i);
            self::assertSame(Status::Pass, $this->finding($report, $ruleId), $ruleId);
        }
        self::assertStringContainsString('ENV001-ENV008', implode("\n", $report->notChecked));
    }

    public function testMissingActivePluginAndTheme(): void
    {
        $this->replaceZip('plugins', ['other/other.php' => "<?php\n/**\n * Plugin Name: Other\n */\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE001'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('themes', ['other/style.css' => "/*\nTheme Name: Other\n*/\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE002'));
    }

    public function testParentThemeAndHeaders(): void
    {
        $this->replaceZip('themes', ['dummy-theme/style.css' =>
            "/*\nTheme Name: Dummy Child\nTemplate: missing-parent\n*/\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE003'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('plugins', ['dummy-plugin/dummy-plugin.php' => "<?php // no header\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE004'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('themes', ['dummy-theme/style.css' => "body { color: red; }\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE005'));
    }

    public function testUploadProblems(): void
    {
        $this->replaceZip('uploads', ['2026/01/photo.txt' => "dummy\n", 'shell.php' => "<?php // dummy\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE011'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('uploads', ['2026/01/empty.txt' => '']);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE009'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('uploads', ['2026/01/photo-150x150.jpg' => "dummy\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE008'));

        DamageGenerator::healthy($this->folder);
        $this->replaceZip('uploads', ['cache/page.html' => "dummy\n", 'old.zip' => "dummy\n"]);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'FILE012'));
        self::assertSame(Status::Fail, $this->finding($report, 'FILE013'));
    }

    public function testAttachmentWithoutFile(): void
    {
        DamageGenerator::mutateSql($this->folder, static fn(string $sql): string => $sql
            . "INSERT INTO `wp_postmeta` VALUES (1,1,'_wp_attached_file','2026/01/missing.jpg');\n");
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE007'));
    }

    public function testBrokenPhpAndEmptyFolder(): void
    {
        $this->replaceZip('plugins', ['dummy-plugin/dummy-plugin.php' =>
            "<?php\n/**\n * Plugin Name: Dummy\n */\nfunction broken( {\n"]);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE010'));

        DamageGenerator::healthy($this->folder);
        // An empty zip is just an end-of-central-directory record.
        file_put_contents(
            $this->folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip',
            "PK\x05\x06" . str_repeat("\0", 18)
        );
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'FILE014'));
    }

    public function testEnvironmentFit(): void
    {
        $config = ['target' => [
            'phpVersion' => '7.4', 'wordpressVersion' => '6.8', 'mysqlVersion' => '8.4',
            'extensions' => ['json', 'zlib'], 'multisite' => true,
            'diskFreeBytes' => 10, 'memoryBytes' => 1024, 'siteUrl' => 'http://other.example',
        ]];
        $report = (new Verifier(['config' => $config]))->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'ENV001'), 'plugin requires PHP 8.0');
        self::assertSame(Status::Unknown, $this->finding($report, 'ENV002'), 'core not in set');
        self::assertSame(Status::Unknown, $this->finding($report, 'ENV003'), 'dump server unknown');
        self::assertSame(Status::Fail, $this->finding($report, 'ENV004'));
        self::assertSame(Status::Fail, $this->finding($report, 'ENV005'));
        self::assertSame(Status::Fail, $this->finding($report, 'ENV006'));
        self::assertSame(Status::Fail, $this->finding($report, 'ENV008'));

        $good = ['target' => [
            'phpVersion' => '8.3', 'extensions' => ['json', 'zlib', 'mysqli', 'curl', 'mbstring'],
            'multisite' => false, 'diskFreeBytes' => 1073741824, 'memoryBytes' => 268435456,
            'siteUrl' => 'http://dummy.example',
        ]];
        $report = (new Verifier(['config' => $good]))->verifyFolder($this->folder);
        foreach (['ENV001', 'ENV004', 'ENV005', 'ENV006', 'ENV007', 'ENV008'] as $ruleId) {
            self::assertSame(Status::Pass, $this->finding($report, $ruleId), $ruleId);
        }
    }
}
