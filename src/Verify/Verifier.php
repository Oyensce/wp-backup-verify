<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

use Oyensce\WpBackupVerify\Archive\EntrySafety;
use Oyensce\WpBackupVerify\Archive\ZipReader;
use Oyensce\WpBackupVerify\Format\UpdraftPlusSet;
use RuntimeException;

/**
 * The verify level: reads archives, restores nothing, runs no backup code.
 * A PASS here means the set is complete and undamaged as far as reading it
 * can tell. It never claims the backup is certain to restore.
 */
final class Verifier
{
    private const MAX_ENTRY_BYTES = 5368709120; // 5 GiB per entry

    public function verifyFolder(string $folder): CheckReport
    {
        $set = UpdraftPlusSet::discover($folder);
        if ($set === null) {
            $foreign = UpdraftPlusSet::foreignFormatFiles($folder);
            $report = new CheckReport('unknown', basename($folder));
            $report->add('format', Status::Unknown, $foreign === []
                ? 'no UpdraftPlus backup set found in this folder'
                : 'looks like another backup format (' . implode(', ', $foreign) . '); only UpdraftPlus sets are verified in this version');
            $report->notChecked('everything: the format is not verified by this version');

            return $report;
        }

        $report = new CheckReport('updraftplus', $set->prefix);
        $missing = $set->missingComponents();
        $report->add(
            'components',
            $missing === [] ? Status::Pass : Status::Fail,
            $missing === []
                ? 'all required components present: ' . implode(', ', UpdraftPlusSet::REQUIRED_COMPONENTS)
                : 'missing component files: ' . implode(', ', $missing),
        );
        $gaps = $set->splitGaps();
        if ($gaps !== []) {
            $report->add('split parts', Status::Fail, 'missing split archive parts: ' . implode(', ', $gaps));
        }

        $wpConfigFound = false;
        foreach ($set->parts as $component => $files) {
            foreach ($files as $file) {
                if ($component === 'db') {
                    $this->verifyDatabase($report, $file);
                } else {
                    $found = $this->verifyZipComponent($report, $component, $file);
                    $wpConfigFound = $wpConfigFound || $found;
                }
            }
        }
        $report->add(
            'wp-config',
            $wpConfigFound ? Status::Pass : Status::Unknown,
            $wpConfigFound
                ? 'wp-config.php is present in the set (contents not read into this report)'
                : 'wp-config.php not found in the set; UpdraftPlus often leaves it out, a restore must recreate it',
        );
        $report->notChecked('whether the restored site runs: that is what the drill level tests');
        $report->notChecked('plugin and theme code quality, malware, and data correctness inside rows');

        return $report;
    }

    private function verifyZipComponent(CheckReport $report, string $component, string $file): bool
    {
        $label = $component . ' archive ' . basename($file);
        try {
            $zip = ZipReader::open($file);
        } catch (RuntimeException $e) {
            $report->add($label, Status::Fail, $e->getMessage());

            return false;
        }
        $wpConfigFound = false;
        $fileCount = 0;
        foreach ($zip->entries() as $entry) {
            $problem = EntrySafety::problem($entry);
            if ($problem !== null) {
                $report->add($label, Status::Fail, $problem);

                return $wpConfigFound;
            }
            if ($entry->isDirectory()) {
                continue;
            }
            $fileCount++;
            if (basename($entry->name) === 'wp-config.php') {
                $wpConfigFound = true;
            }
            try {
                // Inflate fully and verify CRC; content is discarded.
                $zip->readEntry($entry, static function (string $chunk): void {}, self::MAX_ENTRY_BYTES);
            } catch (RuntimeException $e) {
                $report->add($label, str_contains($e->getMessage(), 'encrypted') ? Status::Unknown : Status::Fail, $e->getMessage());

                return $wpConfigFound;
            }
        }
        $report->add(
            $label,
            Status::Pass,
            $fileCount . ' files read and CRC-verified, '
                . round($zip->totalUncompressedBytes() / 1048576, 1) . ' MiB uncompressed',
        );

        return $wpConfigFound;
    }

    private function verifyDatabase(CheckReport $report, string $file): void
    {
        $label = 'database ' . basename($file);
        if (str_ends_with($file, '.crypt')) {
            $report->add($label, Status::Unknown, 'database is encrypted by UpdraftPlus; it cannot be verified without the key');

            return;
        }
        $inspector = new SqlDumpInspector();
        try {
            $this->streamSql($file, $inspector);
        } catch (RuntimeException $e) {
            $report->add($label, Status::Fail, $e->getMessage());

            return;
        }
        $result = $inspector->finish();
        if ($result['truncated']) {
            $report->add($label, Status::Fail, $result['detail']);

            return;
        }
        if ($result['missingCoreTables'] !== []) {
            $report->add(
                $label,
                Status::Fail,
                'core WordPress tables missing from dump: ' . implode(', ', $result['missingCoreTables']),
            );

            return;
        }
        $report->add(
            $label,
            Status::Pass,
            count($result['tables']) . ' tables, core tables present, dump ends cleanly, '
                . round($result['bytes'] / 1048576, 2) . ' MiB of SQL read',
        );
    }

    private function streamSql(string $file, SqlDumpInspector $inspector): void
    {
        $handle = str_ends_with($file, '.gz') ? gzopen($file, 'rb') : fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot open database file: ' . basename($file));
        }
        try {
            $isGzip = str_ends_with($file, '.gz');
            while (!feof($handle)) {
                $chunk = $isGzip ? gzread($handle, 262144) : fread($handle, 262144);
                if ($chunk === false) {
                    throw new RuntimeException('database file is damaged or truncated: ' . basename($file));
                }
                if ($chunk === '') {
                    break;
                }
                $inspector->feed($chunk);
            }
            // A truncated gzip stream must not look like a clean end.
            if ($isGzip && !gzeof($handle)) {
                throw new RuntimeException('database gzip stream ends early: ' . basename($file));
            }
        } finally {
            if (str_ends_with($file, '.gz')) {
                gzclose($handle);
            } else {
                fclose($handle);
            }
        }
    }
}
