<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Unit;

use Oyensce\WpBackupVerify\Sql\SerializedCheck;
use Oyensce\WpBackupVerify\Tests\Fixtures\DamageGenerator;
use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;
use Oyensce\WpBackupVerify\Verify\Verifier;
use PHPUnit\Framework\TestCase;

final class SqlRulesTest extends TestCase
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

    /** @param callable(string): string $mutate */
    private function assertRuleFires(string $ruleId, callable $mutate, Status $expected = Status::Fail): void
    {
        DamageGenerator::healthy($this->folder);
        DamageGenerator::mutateSql($this->folder, $mutate);
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame($expected, $this->finding($report, $ruleId), $ruleId);
    }

    public function testHealthyDumpPassesSqlRules(): void
    {
        $report = (new Verifier())->verifyFolder($this->folder);
        self::assertSame(Status::Pass, $report->status());
        for ($i = 1; $i <= 25; $i++) {
            $ruleId = sprintf('SQL%03d', $i);
            if ($ruleId === 'SQL024') {
                continue; // needs core version.php, reported not checked
            }
            self::assertSame(Status::Pass, $this->finding($report, $ruleId), $ruleId);
        }
    }

    public function testDumpStructureRules(): void
    {
        $this->assertRuleFires('SQL001', static fn(string $sql): string => '');
        $this->assertRuleFires('SQL003', static fn(string $sql): string => $sql . "INSERT INTO `wp_posts` VALUES (9,'open");
        $this->assertRuleFires('SQL004', static fn(string $sql): string => str_replace('-- Dump completed on 2026-01-01', '', $sql));
        $this->assertRuleFires('SQL006', static fn(string $sql): string => str_replace('`wp_posts`', '`zz_posts`', $sql));
        $this->assertRuleFires('SQL007', static fn(string $sql): string => $sql . "INSERT INTO `wp_ghost` VALUES (1);\n");
        $this->assertRuleFires('SQL008', static fn(string $sql): string => $sql . "CREATE TABLE `wp_posts` (ID bigint);\n");
        $this->assertRuleFires('SQL025', static fn(string $sql): string => $sql . "DROP DATABASE wordpress;\n");
    }

    public function testContentRules(): void
    {
        $this->assertRuleFires('SQL009', static fn(string $sql): string => (string) preg_replace('/INSERT INTO `wp_users`[^;]+;/', '', $sql));
        $this->assertRuleFires('SQL010', static fn(string $sql): string => str_replace('administrator', 'subscriber', $sql));
        $this->assertRuleFires('SQL011', static fn(string $sql): string => str_replace("'siteurl'", "'site_url'", $sql));
        $this->assertRuleFires('SQL012', static fn(string $sql): string => str_replace('a:1:{i:0;s:29:', 'a:1:{i:0;s:99:', $sql));
        $this->assertRuleFires('SQL013', static fn(string $sql): string => str_replace(
            "(8,'db_version','57155','yes')",
            "(8,'db_version','57155','yes'),(99,'broken','a:2:{i:0;s:3:\"abc\";}','yes')",
            $sql,
        ));
    }

    public function testSchemaRules(): void
    {
        $this->assertRuleFires('SQL014', static fn(string $sql): string => str_replace(
            'PRIMARY KEY (link_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'PRIMARY KEY (link_id)) ENGINE=InnoDB DEFAULT CHARSET=latin1',
            $sql,
        ));
        $this->assertRuleFires('SQL015', static fn(string $sql): string => str_replace(
            'utf8mb4_unicode_ci',
            'utf8mb4_0900_ai_ci',
            $sql,
        ), Status::Unknown);
        $this->assertRuleFires('SQL016', static fn(string $sql): string => $sql . "-- \xFF\xFE\n");
        $this->assertRuleFires('SQL018', static fn(string $sql): string => str_replace('ENGINE=InnoDB', 'ENGINE=MEMORY', $sql));
        $this->assertRuleFires('SQL019', static fn(string $sql): string => $sql
            . "CREATE DEFINER=`root`@`localhost` VIEW `wp_view` AS SELECT 1;\n");
        $this->assertRuleFires('SQL020', static fn(string $sql): string => str_replace(
            'meta_value longtext, PRIMARY KEY (meta_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;' . "\n" . 'CREATE TABLE `wp_comments`',
            'meta_value longtext, PRIMARY KEY (meta_id), FOREIGN KEY (meta_id) REFERENCES `wp_ghost` (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;' . "\n" . 'CREATE TABLE `wp_comments`',
            $sql,
        ));
        $this->assertRuleFires('SQL021', static fn(string $sql): string => str_replace(
            'COLLATE=utf8mb4_unicode_ci;',
            'COLLATE=utf8mb4_unicode_ci AUTO_INCREMENT=1;',
            $sql,
        ));
        $this->assertRuleFires('SQL023', static fn(string $sql): string => $sql
            . "CREATE TABLE `wp_2_posts` (ID bigint);\n");
    }

    public function testPacketLimitRuleUsesConfig(): void
    {
        $report = (new Verifier(['config' => ['maxPacketBytes' => 10]]))->verifyFolder($this->folder);
        self::assertSame(Status::Fail, $this->finding($report, 'SQL017'));
    }

    public function testSerializedCheckRejectsObjects(): void
    {
        self::assertTrue(SerializedCheck::isValid('a:1:{s:3:"key";i:42;}'));
        self::assertFalse(SerializedCheck::isValid('O:8:"stdClass":0:{}'));
        self::assertFalse(SerializedCheck::isValid('a:1:{i:0;s:99:"short";}'));
        self::assertFalse(SerializedCheck::isValid('not serialized'));
    }

    public function testSqlFuzzNeverCrashes(): void
    {
        mt_srand(20261229);
        for ($round = 0; $round < 40; $round++) {
            $bytes = '';
            for ($i = 0; $i < mt_rand(0, 4096); $i++) {
                $bytes .= chr(mt_rand(0, 255));
            }
            $analyzer = new \Oyensce\WpBackupVerify\Sql\DumpAnalyzer();
            $analyzer->feed($bytes);
            $result = $analyzer->finish();
            self::assertArrayHasKey('tables', $result);
        }
    }
}
