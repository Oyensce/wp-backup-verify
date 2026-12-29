<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

use Oyensce\WpBackupVerify\Format\WpressReader;
use Oyensce\WpBackupVerify\Sql\DumpAnalyzer;

/**
 * Verify level for All-in-One WP Migration .wpress archives. Reads the
 * container, checks entry safety, package.json, and the database.sql dump
 * with the same streaming analyzer as UpdraftPlus sets. Restores nothing
 * and runs no backup code; a PASS never claims the site will restore.
 */
final class WpressVerifier
{
    public function verify(string $path): CheckReport
    {
        $started = microtime(true);
        $report = new CheckReport('all-in-one-wp-migration', basename($path));
        $read = WpressReader::read($path);
        $entries = $read['entries'];

        if ($read['problems'] !== []) {
            foreach ($read['problems'] as $problem) {
                $report->add('archive structure', Status::Fail, $problem);
            }
        } elseif ($entries === []) {
            $report->add('archive structure', Status::Fail, 'archive contains no entries');
        } else {
            $report->add(
                'archive structure',
                Status::Pass,
                count($entries) . ' entries, end-of-archive marker present'
            );
        }

        $unsafe = [];
        $byName = [];
        foreach ($entries as $entry) {
            $byName[$entry['name']] = $entry;
            if (str_starts_with($entry['name'], '/') || str_contains($entry['name'], '../')
                || str_ends_with($entry['name'], '/..') || str_contains($entry['name'], '\\')) {
                $unsafe[] = $entry['name'];
            }
        }
        if ($unsafe !== []) {
            $report->add(
                'entry safety',
                Status::Fail,
                'dangerous entry names: ' . implode(', ', array_slice($unsafe, 0, 5))
            );
        } elseif ($entries !== []) {
            $report->add('entry safety', Status::Pass, 'no absolute or traversing entry names');
        }

        $package = $byName['package.json'] ?? null;
        if ($package === null) {
            $report->add(
                'package.json',
                Status::Unknown,
                'package.json not found; site metadata cannot be checked'
            );
        } else {
            $json = '';
            WpressReader::streamEntry(
                $path,
                $package['offset'],
                min($package['size'], 1048576),
                static function (string $chunk) use (&$json): void {
                    $json .= $chunk;
                }
            );
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $report->add('package.json', Status::Pass, 'valid JSON site metadata present');
            } else {
                $report->add('package.json', Status::Fail, 'package.json is not valid JSON');
            }
        }

        $database = $byName['database.sql'] ?? null;
        if ($database === null) {
            $report->add('database dump', Status::Fail, 'database.sql not found in the archive');
        } elseif ($database['size'] === 0) {
            $report->add('database dump', Status::Fail, 'database.sql is empty');
        } else {
            $analyzer = new DumpAnalyzer();
            WpressReader::streamEntry(
                $path,
                $database['offset'],
                $database['size'],
                static function (string $chunk) use ($analyzer): void {
                    $analyzer->feed($chunk);
                }
            );
            $sql = $analyzer->finish();
            $missing = array_values(array_filter(
                is_array($sql['missingCore'] ?? null) ? $sql['missingCore'] : [],
                static fn(mixed $item): bool => is_string($item)
            ));
            if (($sql['truncated'] ?? false) === true) {
                $report->add('database dump', Status::Fail, 'database.sql looks truncated');
            } elseif ($missing !== []) {
                $report->add(
                    'database dump',
                    Status::Unknown,
                    'core tables not found for: ' . implode(', ', $missing)
                );
            } else {
                $report->add(
                    'database dump',
                    Status::Pass,
                    'database.sql analyzed, core tables present, no truncation seen'
                );
            }
        }

        $report->notChecked('whether the restored site runs: drill supports UpdraftPlus sets only');
        $report->notChecked('plugin and theme code quality, malware, and data correctness inside rows');
        $report->durationSeconds = microtime(true) - $started;

        return $report;
    }
}
