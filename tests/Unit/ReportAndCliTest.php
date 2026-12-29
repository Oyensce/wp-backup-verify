<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Cli\Application;
use Oyensce\WpBackupVerify\Engine\Severity;
use Oyensce\WpBackupVerify\Report\HtmlReporter;
use Oyensce\WpBackupVerify\Report\JunitReporter;
use Oyensce\WpBackupVerify\Tests\Fixtures\DamageGenerator;
use Oyensce\WpBackupVerify\Tests\Fixtures\FixtureBuilder;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class ReportAndCliTest extends TestCase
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
        $code = (new Application(programName: 'php wp-backup-verify.phar'))->run($arguments, $stdout, $stderr);
        rewind($stdout);
        rewind($stderr);

        return [$code, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    public function testHtmlAndJunitReportsEscapeAndCarryNoSecrets(): void
    {
        $report = (new Verifier())->verifyFolder($this->folder);
        $html = (new HtmlReporter())->render($report, 'verify');
        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringNotContainsString('http://', str_replace('http://dummy.example', '', $html));
        self::assertStringNotContainsString('dummy-secret-value', $html);
        self::assertStringNotContainsString('dummyhashnotreal', $html);

        $junit = (new JunitReporter())->render($report, 'verify');
        self::assertStringContainsString('<testsuite', $junit);
        self::assertStringContainsString('failures="0"', $junit);
        $xml = simplexml_load_string($junit);
        self::assertNotFalse($xml);
    }

    public function testCommands(): void
    {
        [$code, $out] = $this->runCli(['list', $this->folder]);
        self::assertSame(0, $code);
        self::assertStringContainsString(FixtureBuilder::PREFIX, $out);

        [$code, $out] = $this->runCli(['inspect', $this->folder]);
        self::assertSame(0, $code);
        self::assertStringContainsString('db:', $out);

        [$code, $out] = $this->runCli(['rules', 'SQL']);
        self::assertSame(0, $code);
        self::assertStringContainsString('SQL025', $out);
        self::assertStringNotContainsString('SET001', $out);

        [$code, $out] = $this->runCli(['explain', 'arc004']);
        self::assertSame(0, $code);
        self::assertStringContainsString('ARC004', $out);

        [$code] = $this->runCli(['explain', 'NOPE']);
        self::assertSame(2, $code);

        [$code, $out] = $this->runCli(['doctor']);
        self::assertSame(0, $code);
        self::assertStringContainsString('PHP ', $out);

        [$code, $out] = $this->runCli(['verify', $this->folder, '--quiet']);
        self::assertSame(0, $code);
        self::assertSame("Result: PASS\n", $out);

        [$code, $out] = $this->runCli(['compare', $this->folder, $this->folder]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Size change: +0.00 MiB', $out);
    }

    public function testFolderArgumentErrorsNameTheProblem(): void
    {
        [$code, , $err] = $this->runCli(['verify']);
        self::assertSame(2, $code);
        self::assertStringContainsString('give the folder holding the backup set', $err);

        [$code, , $err] = $this->runCli(['verify', $this->folder . '/no-such-folder-xyz']);
        self::assertSame(2, $code);
        self::assertStringContainsString('no-such-folder-xyz', $err);
        self::assertStringContainsString('does not exist', $err);

        $file = $this->folder . '/a-file.txt';
        file_put_contents($file, "dummy\n");
        foreach ([['verify', $file], ['list', $file], ['inspect', $file], ['compare', $this->folder, $file]] as $args) {
            [$code, , $err] = $this->runCli($args);
            self::assertSame(2, $code, implode(' ', $args));
            self::assertStringContainsString('is not a folder', $err, implode(' ', $args));
        }
    }

    public function testRulesUnknownGroupIsBadInput(): void
    {
        [$code, $out, $err] = $this->runCli(['rules', 'BOGUS']);
        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertSame("Error: give a rule group: SET, ARC, SEC, SQL, FILE, ENV, or DRL. Run rules to list every rule.\n", $err);

        [$code, $out] = $this->runCli(['rules', 'set']);
        self::assertSame(0, $code);
        self::assertStringContainsString('SET001', $out);
        self::assertStringNotContainsString('ARC001', $out);

        [$code, $out] = $this->runCli(['rules']);
        self::assertSame(0, $code);
        self::assertStringContainsString('SET001', $out);
        self::assertStringContainsString('DRL', $out);
    }

    public function testReportCommandWritesHtmlFile(): void
    {
        $output = $this->folder . '/report.html';
        [$code, $out] = $this->runCli(['report', $this->folder, '--output=' . $output]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Report written', $out);
        self::assertFileExists($output);
        self::assertStringContainsString('<!DOCTYPE html>', (string) file_get_contents($output));
        unlink($output);
    }

    public function testConfigFileAndFailOn(): void
    {
        $config = $this->folder . '/config.json';
        file_put_contents($config, json_encode(['profile' => 'quick', 'skip' => ['SET009']]));
        DamageGenerator::unknownFile($this->folder);
        [$code] = $this->runCli(['verify', $this->folder, '--config=' . $config]);
        self::assertSame(0, $code);
        unlink($config);
        unlink($this->folder . '/notes.txt');

        file_put_contents($config, '{"bogus": true}');
        [$code, , $err] = $this->runCli(['verify', $this->folder, '--config=' . $config]);
        self::assertSame(2, $code);
        self::assertStringContainsString('unknown config key', $err);
        unlink($config);

        // Warning failures do not fail when --fail-on=critical.
        DamageGenerator::removeComponent($this->folder, 'themes');
        [$code] = $this->runCli(['verify', $this->folder]);
        self::assertSame(1, $code);
        [$code] = $this->runCli(['verify', $this->folder, '--fail-on=critical', '--only=SET003']);
        self::assertSame(3, $code, 'no deciding findings at critical level means UNKNOWN, never PASS');
    }

    public function testPasswordFile(): void
    {
        try {
            FixtureBuilder::encryptedSet($this->folder);
        } catch (\RuntimeException $e) {
            self::markTestSkipped($e->getMessage());
        }
        $passwordFile = $this->folder . '/password.txt';
        file_put_contents($passwordFile, "wrong-password\n");
        [$code, $out] = $this->runCli(['verify', $this->folder, '--password-file=' . $passwordFile]);
        self::assertSame(1, $code);
        self::assertStringContainsString('ARC011', $out);
        self::assertStringNotContainsString('wrong-password', $out);

        file_put_contents($passwordFile, "correct-password\n");
        [, $out] = $this->runCli(['verify', $this->folder, '--password-file=' . $passwordFile]);
        self::assertStringContainsString('[PASS] ARC011', $out);
        self::assertStringNotContainsString('correct-password', $out);
        unlink($passwordFile);
    }

    public function testStatusAggregationMutationsAreCaught(): void
    {
        // Each case pins one aggregation decision; flipping the logic in
        // CheckReport::status must break at least one of these.
        $report = new CheckReport('updraftplus', 'x');
        self::assertSame(Status::Unknown, $report->status(), 'no findings is UNKNOWN');

        $report->rule('SET009', Status::Fail, 'info failure');
        self::assertSame(Status::Unknown, $report->status(), 'info alone cannot decide');

        $report->rule('SET001', Status::Pass, 'ok');
        self::assertSame(Status::Pass, $report->status(), 'info failure does not block PASS');

        $report->rule('ARC010', Status::Unknown, 'encrypted');
        self::assertSame(Status::Unknown, $report->status(), 'critical unknown blocks PASS');

        $report->rule('SET002', Status::Fail, 'missing');
        self::assertSame(Status::Fail, $report->status(), 'warning failure decides FAIL');

        $report->failOn = Severity::Critical;
        self::assertSame(Status::Unknown, $report->status(), 'fail-on critical ignores warning failure');
    }

    public function testLargeArchiveStaysWithinMemoryBound(): void
    {
        $file = $this->folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        // Incompressible dummy data, built in chunks to keep the test light.
        $handle = fopen('php://temp', 'r+b');
        self::assertIsResource($handle);
        for ($i = 0; $i < 256; $i++) {
            fwrite($handle, random_bytes(65536)); // 16 MiB total
        }
        rewind($handle);
        $zip->addFromString('2026/01/big.bin', (string) stream_get_contents($handle));
        fclose($handle);
        $zip->close();
        $before = memory_get_peak_usage(true);
        $report = (new Verifier())->verifyFolder($this->folder);
        $peak = memory_get_peak_usage(true);
        self::assertSame(Status::Pass, $report->status());
        self::assertLessThan(64 * 1048576, $peak - $before + 16 * 1048576, 'streaming keeps memory bounded');
    }
}
