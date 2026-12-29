<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Archive\ArchiveException;
use Oyensce\WpBackupVerify\Archive\GzipReader;
use Oyensce\WpBackupVerify\Archive\TarReader;
use Oyensce\WpBackupVerify\Archive\ZipReader;
use Oyensce\WpBackupVerify\Discovery\SetDiscovery;
use Oyensce\WpBackupVerify\Rule\Catalog;
use Oyensce\WpBackupVerify\Tests\Fixtures\DamageGenerator;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class RuleFindingsTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/wp-backup-verify-fixture-' . bin2hex(random_bytes(4));
        DamageGenerator::healthy($this->folder);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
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

    public function testHealthySetPassesCoreRules(): void
    {
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $report->status());
        foreach (['SET001', 'SET006', 'SET008', 'ARC004', 'ARC005', 'SEC001', 'SEC010', 'SQL005'] as $ruleId) {
            self::assertSame(Status::Pass, $this->finding($report, $ruleId), $ruleId);
        }
    }

    public function testMissingComponentsFireTheirRules(): void
    {
        $cases = ['db' => 'SET001', 'plugins' => 'SET002', 'themes' => 'SET003',
            'uploads' => 'SET004', 'others' => 'SET005'];
        foreach ($cases as $component => $ruleId) {
            DamageGenerator::healthy($this->folder);
            DamageGenerator::removeComponent($this->folder, $component);
            $report = (new Verifier())->verifyFolder($this->folder);
            self::assertSame(Status::Fail, $this->finding($report, $ruleId), $ruleId);
            self::assertSame(Status::Fail, $report->status(), $ruleId);
        }
    }

    public function testSetDamageRules(): void
    {
        DamageGenerator::emptyFile($this->folder);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'SET008'));

        DamageGenerator::healthy($this->folder);
        DamageGenerator::unknownFile($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'SET009'));
        self::assertSame(Status::Pass, $report->status(), 'info findings must not fail the set');

        DamageGenerator::healthy($this->folder);
        DamageGenerator::duplicatePart($this->folder);
        self::assertSame(Status::Fail, $this->finding((new Verifier())->verifyFolder($this->folder), 'SET010'));

        DamageGenerator::healthy($this->folder);
        DamageGenerator::secondSet($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'SET007'));
        self::assertSame(Status::Pass, $report->status());
        self::assertCount(2, (new SetDiscovery())->scan($this->folder)['sets']);
    }

    public function testLogRules(): void
    {
        DamageGenerator::logWithError($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'SET011'));
        self::assertSame(Status::Fail, $this->finding($report, 'SET012'));

        DamageGenerator::healthy($this->folder);
        DamageGenerator::logComplete($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $this->finding($report, 'SET011'));
        self::assertSame(Status::Pass, $this->finding($report, 'SET012'));
    }

    public function testArchiveDamageRules(): void
    {
        $cases = [
            ['gzipTrailer', 'ARC005'], ['extensionMismatch', 'ARC014'],
            ['duplicateEntry', 'ARC008'], ['crcDamage', 'ARC004'],
            ['unsupportedMethod', 'ARC009'], ['zip64Marker', 'ARC013'],
            ['invalidUtf8Name', 'ARC012'],
        ];
        foreach ($cases as [$method, $ruleId]) {
            DamageGenerator::healthy($this->folder);
            DamageGenerator::$method($this->folder);
            $report = (new Verifier())->verifyFolder($this->folder);
            self::assertSame(Status::Fail, $this->finding($report, $ruleId), $ruleId . ' via ' . $method);
            self::assertSame(Status::Fail, $report->status(), $ruleId);
        }
    }

    public function testZip64Archives(): void
    {
        // Healthy ZIP64: extra-field sizes and offset, CRC checked.
        DamageGenerator::zip64Uploads($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $this->finding($report, 'ARC013'));
        self::assertSame(Status::Pass, $this->finding($report, 'ARC004'));
        self::assertSame(Status::Pass, $report->status());

        $zip = ZipReader::open($this->folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip');
        self::assertCount(1, $zip->entries());
        $entry = $zip->entries()[0];
        self::assertSame('2026/01/photo.txt', $entry->name);
        self::assertSame(strlen(str_repeat("dummy zip64 upload\n", 40)), $entry->uncompressedBytes);
        self::assertSame(0, $entry->localOffset);
        $content = '';
        $zip->readEntry($entry, static function (string $chunk) use (&$content): void {
            $content .= $chunk;
        }, 1048576);
        self::assertSame(str_repeat("dummy zip64 upload\n", 40), $content);

        // Healthy ZIP64 end record behind a saturated classic end record.
        DamageGenerator::healthy($this->folder);
        DamageGenerator::zip64EndRecord($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $this->finding($report, 'ARC013'));
        self::assertSame(Status::Pass, $report->status());

        // Damaged ZIP64 never passes.
        $cases = [
            ['zip64TruncatedExtra', 'ARC013'],
            ['zip64MissingEndRecord', 'ARC013'],
            ['zip64BeyondLimit', 'SEC005'],
            ['zip64CrcDamage', 'ARC004'],
        ];
        foreach ($cases as [$method, $ruleId]) {
            DamageGenerator::healthy($this->folder);
            DamageGenerator::$method($this->folder);
            $report = (new Verifier())->verifyFolder($this->folder);
            self::assertSame(Status::Fail, $this->finding($report, $ruleId), $ruleId . ' via ' . $method);
            self::assertSame(Status::Fail, $report->status(), $ruleId . ' via ' . $method);
        }
    }

    public function testSecurityRules(): void
    {
        $cases = [
            ['absolutePath', 'SEC002'], ['controlName', 'SEC009'],
            ['deepNesting', 'SEC008'], ['caseCollision', 'SEC010'],
        ];
        foreach ($cases as [$method, $ruleId]) {
            DamageGenerator::healthy($this->folder);
            DamageGenerator::$method($this->folder);
            $report = (new Verifier())->verifyFolder($this->folder);
            self::assertSame(Status::Fail, $this->finding($report, $ruleId), $ruleId . ' via ' . $method);
        }
    }

    public function testTarRules(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        DamageGenerator::tarWithHardlink($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'SEC004'));
        self::assertSame(Status::Fail, $report->status(), 'a hardlink tar is dangerous even though tar sets are not verified yet');

        unlink($this->folder . '/dummy.tar');
        DamageGenerator::truncatedTar($this->folder);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'ARC006'));
    }

    public function testCatalogCoversWholeSpecification(): void
    {
        self::assertCount(103, Catalog::all());
        self::assertNotNull(Catalog::find('sql025'));
        self::assertNull(Catalog::find('NOPE001'));
        foreach (Catalog::all() as $rule) {
            self::assertNotSame('', $rule->remedy, $rule->id);
            self::assertNotSame('', $rule->explanation, $rule->id);
        }
    }

    public function testFuzzParsersNeverPassOrCrash(): void
    {
        mt_srand(20261229);
        for ($round = 0; $round < 60; $round++) {
            $bytes = '';
            for ($i = 0; $i < mt_rand(0, 2048); $i++) {
                $bytes .= chr(mt_rand(0, 255));
            }
            $file = $this->folder . '/fuzz.bin';
            file_put_contents($file, $bytes);
            foreach (['zip', 'gzip', 'tar'] as $kind) {
                try {
                    if ($kind === 'zip') {
                        ZipReader::open($file);
                    } elseif ($kind === 'gzip') {
                        GzipReader::stream($file, static function (string $chunk): void {});
                    } else {
                        TarReader::entries($file);
                    }
                } catch (ArchiveException) {
                    // Expected: damaged input is rejected with a rule ID.
                }
            }
            unlink($file);
        }
        self::addToAssertionCount(1); // reaching here means no parser crashed
    }

    public function testOnlyAndSkipOptions(): void
    {
        DamageGenerator::emptyFile($this->folder);
        $only = (new Verifier(['only' => ['SET']]))->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($only, 'SET008'));
        self::assertNull($this->finding($only, 'ARC004'));

        $skip = (new Verifier(['skip' => ['SET008']]))->verifyFolder($this->folder);
        self::assertNull($this->finding($skip, 'SET008'));
    }

    public function testMissingWpConfigDoesNotBlockPass(): void
    {
        // Others without wp-config.php: normal for UpdraftPlus free sets.
        $file = $this->folder . '/' . FixtureBuilder::PREFIX . '-others.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('index.php', "<?php // dummy\n");
        $zip->close();
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $report->status());
        self::assertStringContainsString('wp-config.php content: not in the set', implode("\n", $report->notChecked));
    }
}
