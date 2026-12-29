<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

use Oyensce\WpBackupVerify\Archive\ArchiveException;
use Oyensce\WpBackupVerify\Archive\EntrySafety;
use Oyensce\WpBackupVerify\Archive\GzipReader;
use Oyensce\WpBackupVerify\Archive\TarReader;
use Oyensce\WpBackupVerify\Archive\ZipReader;
use Oyensce\WpBackupVerify\Discovery\BackupSet;
use Oyensce\WpBackupVerify\Discovery\SetDiscovery;
use Oyensce\WpBackupVerify\Format\UpdraftPlusFormat;
use Oyensce\WpBackupVerify\Sql\DumpAnalyzer;
use Oyensce\WpBackupVerify\Sql\SerializedCheck;

/**
 * The verify level: reads archives, restores nothing, runs no backup code.
 * A PASS means complete and undamaged as far as reading can tell. It never
 * claims the backup is certain to restore; that is what drill tests.
 */
final class Verifier
{
    private const MAX_ENTRY_BYTES = 5368709120; // 5 GiB per entry

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(private readonly array $options = []) {}

    public function verifyFolder(string $folder): CheckReport
    {
        $started = microtime(true);
        $scan = (new SetDiscovery())->scan($folder);
        $set = $scan['sets'] === [] ? null : $scan['sets'][array_key_last($scan['sets'])];
        if ($set === null) {
            $wpress = array_values(array_filter(
                $scan['foreignFiles'],
                static fn(string $name): bool => str_ends_with($name, '.wpress')
            ));
            if ($wpress !== []) {
                sort($wpress);

                return (new WpressVerifier())->verify($folder . '/' . $wpress[array_key_last($wpress)]);
            }
            $report = new CheckReport('unknown', basename($folder));
            $this->foreignFindings($report, $folder, $scan['foreignFiles']);
            $report->notChecked('everything: the format is not verified by this version');
            $report->durationSeconds = microtime(true) - $started;

            return $report;
        }

        $report = new CheckReport('updraftplus', $set->prefix);
        $context = $this->gather($folder, $set, $scan);
        $this->setRules($report, $set, $scan, $context);
        $this->archiveRules($report, $context);
        $this->securityRules($report, $context);
        $context['sql'] = $this->databaseRules($report, $context);
        $this->fileRules($report, $context);
        $this->environmentRules($report, $context);
        $report->notChecked('whether the restored site runs: that is what the drill level tests');
        $report->notChecked('plugin and theme code quality, malware, and data correctness inside rows');
        if ($this->profile() === 'deep' && count($scan['sets']) >= 2) {
            $previous = $scan['sets'][count($scan['sets']) - 2];
            $ratio = $previous->totalBytes() > 0 ? $set->totalBytes() / $previous->totalBytes() : 1.0;
            if ($ratio < 0.5) {
                $report->rule(
                    'SET007',
                    Status::Fail,
                    'newest set is ' . round($ratio * 100) . '% of the previous set size; a drastic drop can mean a partial backup'
                );
            }
        }
        if ($this->profile() === 'quick') {
            $report->notChecked('entry CRC values: the quick profile reads archive structure only');
        }
        $report->durationSeconds = microtime(true) - $started;

        return $report;
    }

    /**
     * Read the set once and keep only structure: names, sizes, counts, and
     * small header files. Row data and secrets never enter the context.
     *
     * @param array{sets: list<BackupSet>, unknownFiles: list<string>, foreignFiles: list<string>, logFiles: list<string>} $scan
     * @return array<string, mixed>
     */
    public function gather(string $folder, BackupSet $set, array $scan): array
    {
        $archives = [];
        $errors = [];
        $entriesByComponent = [];
        $smallFiles = [];
        $wpConfigFound = false;
        $unreadable = [];
        $coreFound = isset($set->parts['wpcore']);
        $quick = $this->profile() === 'quick';
        $maxSize = is_int($this->options['maxSizeBytes'] ?? null) ? $this->options['maxSizeBytes'] : 0;

        foreach ($set->parts as $component => $files) {
            foreach ($files as $file) {
                if ($maxSize > 0 && (int) filesize($file) > $maxSize) {
                    $errors[] = ['ruleId' => 'SEC005', 'evidence' => basename($file) . ' exceeds --max-size'];
                }
                if ($component === 'db') {
                    continue;
                }
                $magic = self::magic($file);
                if ($magic !== 'zip') {
                    $errors[] = ['ruleId' => 'ARC014', 'evidence' => basename($file) . ' is named .zip but does not start with a zip header'];
                    continue;
                }
                try {
                    $zip = ZipReader::open($file);
                } catch (ArchiveException $e) {
                    $errors[] = ['ruleId' => $e->ruleId, 'evidence' => $e->getMessage()];
                    $unreadable[$component] = true;
                    continue;
                }
                $names = [];
                foreach ($zip->entries() as $entry) {
                    $names[] = $entry->name;
                    $entriesByComponent[$component][] = [
                        'name' => $entry->name, 'size' => $entry->uncompressedBytes,
                        'compressed' => $entry->compressedBytes, 'method' => $entry->method,
                        'encrypted' => $entry->isEncrypted(), 'file' => basename($file),
                    ];
                    $problem = EntrySafety::problem($entry);
                    if ($problem !== null) {
                        $errors[] = ['ruleId' => $problem['ruleId'], 'evidence' => $problem['detail'] . ' in ' . basename($file)];
                    }
                    if (basename($entry->name) === 'wp-config.php') {
                        $wpConfigFound = true;
                    }
                    if ($entry->isDirectory()) {
                        continue;
                    }
                    $wantContent = self::wantsContent($component, $entry->name)
                        && $entry->uncompressedBytes <= 262144;
                    if ($quick && !$wantContent) {
                        continue;
                    }
                    $content = '';
                    try {
                        $zip->readEntry($entry, static function (string $chunk) use (&$content, $wantContent): void {
                            if ($wantContent && strlen($content) < 262144) {
                                $content .= $chunk;
                            }
                        }, self::MAX_ENTRY_BYTES);
                    } catch (ArchiveException $e) {
                        $errors[] = ['ruleId' => $e->ruleId, 'evidence' => $e->getMessage() . ' in ' . basename($file)];
                        if ($e->ruleId === 'ARC010') {
                            $unreadable[$component] = true;
                        }
                        continue;
                    }
                    if ($wantContent) {
                        $smallFiles[$component . ':' . $entry->name] = $content;
                    }
                }
                $archives[] = ['file' => basename($file), 'component' => $component, 'entries' => $names,
                    'uncompressedBytes' => $zip->totalUncompressedBytes()];
            }
        }

        return [
            'folder' => $folder, 'set' => $set, 'scan' => $scan, 'archives' => $archives,
            'errors' => $errors, 'entries' => $entriesByComponent, 'smallFiles' => $smallFiles,
            'wpConfigFound' => $wpConfigFound, 'coreFound' => $coreFound,
            'unreadable' => array_keys($unreadable),
        ];
    }

    private static function wantsContent(string $component, string $name): bool
    {
        if (str_ends_with($name, 'style.css') || basename($name) === 'version.php') {
            return true;
        }
        if (str_ends_with($name, '.php') && in_array($component, ['plugins', 'themes', 'others', 'mu-plugins', 'wpcore'], true)) {
            return true;
        }
        // Plugin main files sit one folder deep; headers live in the head.
        return $component === 'plugins' && substr_count(trim($name, '/'), '/') === 1
            && str_ends_with($name, '.php');
    }

    private static function magic(string $file): string
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return 'unreadable';
        }
        $head = (string) fread($handle, 4);
        fclose($handle);
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
            return 'zip';
        }
        if (str_starts_with($head, "\x1f\x8b")) {
            return 'gzip';
        }

        return 'other';
    }

    /** @param list<string> $foreignFiles */
    private function foreignFindings(CheckReport $report, string $folder, array $foreignFiles): void
    {
        foreach ($foreignFiles as $name) {
            if (str_ends_with($name, '.tar')) {
                try {
                    $entries = TarReader::entries($folder . '/' . $name);
                    foreach ($entries as $entry) {
                        if ($entry['type'] === '1') {
                            $this->emit($report, 'SEC004', Status::Fail, 'hardlink entry ' . $entry['name'] . ' in ' . $name);
                        }
                        if ($entry['type'] === '2') {
                            $this->emit($report, 'SEC003', Status::Fail, 'symlink entry ' . $entry['name'] . ' in ' . $name);
                        }
                    }
                    $this->emit($report, 'ARC006', Status::Pass, $name . ' tar structure reads cleanly, but tar sets are not verified yet');
                } catch (ArchiveException $e) {
                    $this->emit($report, $e->ruleId, Status::Fail, $e->getMessage());
                }
            }
        }
        $report->add('format', Status::Unknown, $foreignFiles === []
            ? 'no UpdraftPlus backup set found in this folder'
            : 'looks like another backup format (' . implode(', ', $foreignFiles) . '); only UpdraftPlus sets are verified in this version');
    }

    /**
     * @param array{sets: list<BackupSet>, unknownFiles: list<string>, foreignFiles: list<string>, logFiles: list<string>} $scan
     * @param array<string, mixed> $context
     */
    private function setRules(CheckReport $report, BackupSet $set, array $scan, array $context): void
    {
        $componentRules = ['db' => 'SET001', 'plugins' => 'SET002', 'themes' => 'SET003',
            'uploads' => 'SET004', 'others' => 'SET005'];
        foreach ($componentRules as $component => $ruleId) {
            $present = isset($set->parts[$component]);
            $this->emit(
                $report,
                $ruleId,
                $present ? Status::Pass : Status::Fail,
                $present ? $component . ' component present (' . count($set->parts[$component]) . ' file(s))'
                    : $component . ' component file is missing from the set'
            );
        }
        $gaps = self::splitGaps($set);
        $this->emit(
            $report,
            'SET006',
            $gaps === [] ? Status::Pass : Status::Fail,
            $gaps === [] ? 'split archive parts are complete' : 'missing split archive parts: ' . implode(', ', $gaps)
        );
        $setCount = count($scan['sets']);
        $this->emit(
            $report,
            'SET007',
            $setCount <= 1 ? Status::Pass : Status::Fail,
            $setCount <= 1 ? 'one backup run in the folder'
                : $setCount . ' backup runs share the folder; the newest (' . $set->prefix . ') was verified'
        );
        $empty = [];
        foreach ($set->parts as $files) {
            foreach ($files as $file) {
                if ((int) filesize($file) === 0) {
                    $empty[] = basename($file);
                }
            }
        }
        $this->emit(
            $report,
            'SET008',
            $empty === [] ? Status::Pass : Status::Fail,
            $empty === [] ? 'no empty backup files' : 'empty backup files: ' . implode(', ', $empty)
        );
        $this->emit(
            $report,
            'SET009',
            $scan['unknownFiles'] === [] ? Status::Pass : Status::Fail,
            $scan['unknownFiles'] === [] ? 'every file belongs to the set'
                : 'unrecognized files in the folder: ' . implode(', ', array_slice($scan['unknownFiles'], 0, 10))
        );
        $this->emit(
            $report,
            'SET010',
            $set->duplicates === [] ? Status::Pass : Status::Fail,
            $set->duplicates === [] ? 'no duplicate component files'
                : 'duplicate component files: ' . implode(', ', $set->duplicates)
        );
        $this->logRules($report, $scan['logFiles']);
    }

    /** @param list<string> $logFiles */
    private function logRules(CheckReport $report, array $logFiles): void
    {
        if ($logFiles === []) {
            $report->notChecked('backup log: no log file in the folder (SET011, SET012)');

            return;
        }
        $errorLines = 0;
        $completed = false;
        foreach ($logFiles as $logFile) {
            $handle = fopen($logFile, 'rb');
            if ($handle === false) {
                continue;
            }
            while (($line = fgets($handle, 8192)) !== false) {
                if (preg_match('/\b(error|failed|failure|exception)\b/i', $line) === 1) {
                    $errorLines++;
                }
                if (preg_match('/backup (complete|completed|finished|successful)/i', $line) === 1) {
                    $completed = true;
                }
            }
            fclose($handle);
        }
        $this->emit(
            $report,
            'SET011',
            $errorLines === 0 ? Status::Pass : Status::Fail,
            $errorLines === 0 ? 'backup log reports no errors' : 'backup log contains ' . $errorLines . ' error line(s)'
        );
        $this->emit(
            $report,
            'SET012',
            $completed ? Status::Pass : Status::Fail,
            $completed ? 'backup log shows completion' : 'backup log never shows completion; the run may have stopped early'
        );
    }

    /** @param array<string, mixed> $context */
    private function archiveRules(CheckReport $report, array $context): void
    {
        /** @var list<array{ruleId: string, evidence: string}> $errors */
        $errors = $context['errors'];
        $byRule = [];
        foreach ($errors as $error) {
            $byRule[$error['ruleId']][] = $error['evidence'];
        }
        // Duplicate and case-colliding entries are judged per archive.
        /** @var list<array{file: string, component: string, entries: list<string>, uncompressedBytes: int}> $archives */
        $archives = $context['archives'];
        foreach ($archives as $archive) {
            $seen = [];
            $seenFolded = [];
            foreach ($archive['entries'] as $name) {
                if (isset($seen[$name])) {
                    $byRule['ARC008'][] = 'duplicate entry ' . $name . ' in ' . $archive['file'];
                }
                $folded = strtolower($name);
                if (isset($seenFolded[$folded]) && $seenFolded[$folded] !== $name) {
                    $byRule['SEC010'][] = 'entries ' . $seenFolded[$folded] . ' and ' . $name . ' collide on case-insensitive filesystems';
                }
                $seen[$name] = true;
                $seenFolded[$folded] = $name;
            }
        }
        $context['byRule'] = $byRule;
        $passEvidence = [
            'ARC001' => 'archive headers read cleanly', 'ARC002' => 'no archive ends early',
            'ARC003' => 'zip central directories are present', 'ARC004' => 'every entry CRC matches',
            'ARC007' => 'entry sizes match their headers', 'ARC008' => 'no duplicate entries',
            'ARC009' => 'compression methods are supported', 'ARC010' => 'no encrypted entries without a password',
            'ARC012' => 'entry names are valid UTF-8', 'ARC013' => 'ZIP64 archives read within the supported limits',
            'ARC014' => 'file extensions match their content', 'ARC015' => 'every archive could be read',
        ];
        foreach ($passEvidence as $ruleId => $evidence) {
            if (isset($byRule[$ruleId])) {
                $status = $ruleId === 'ARC010' ? Status::Unknown : Status::Fail;
                $this->emit($report, $ruleId, $status, implode('; ', array_slice($byRule[$ruleId], 0, 5)));
            } elseif ($ruleId !== 'ARC004' || $this->profile() !== 'quick') {
                $this->emit($report, $ruleId, Status::Pass, $evidence);
            }
        }
        $this->passwordRule($report, $context);
        $report->notChecked('tar structure (ARC006): UpdraftPlus sets carry no tar files');
    }

    /** @param array<string, mixed> $context */
    private function securityRules(CheckReport $report, array $context): void
    {
        /** @var list<array{ruleId: string, evidence: string}> $errors */
        $errors = $context['errors'];
        $byRule = [];
        foreach ($errors as $error) {
            $byRule[$error['ruleId']][] = $error['evidence'];
        }
        /** @var list<array{file: string, component: string, entries: list<string>, uncompressedBytes: int}> $archives */
        $archives = $context['archives'];
        foreach ($archives as $archive) {
            $seenFolded = [];
            foreach ($archive['entries'] as $name) {
                $folded = strtolower($name);
                if (isset($seenFolded[$folded]) && $seenFolded[$folded] !== $name) {
                    $byRule['SEC010'][] = 'entries ' . $seenFolded[$folded] . ' and ' . $name . ' collide on case-insensitive filesystems';
                }
                $seenFolded[$folded] = $name;
            }
        }
        $passEvidence = [
            'SEC001' => 'no path traversal entries', 'SEC002' => 'no absolute path entries',
            'SEC003' => 'no symlink entries', 'SEC005' => 'archives stay within the expansion limit',
            'SEC006' => 'compression ratios are sane', 'SEC007' => 'entry counts are within limits',
            'SEC008' => 'entry nesting is within limits', 'SEC009' => 'entry names carry no control characters',
            'SEC010' => 'no case-insensitive name collisions',
        ];
        foreach ($passEvidence as $ruleId => $evidence) {
            $this->emit(
                $report,
                $ruleId,
                isset($byRule[$ruleId]) ? Status::Fail : Status::Pass,
                isset($byRule[$ruleId]) ? implode('; ', array_slice($byRule[$ruleId], 0, 5)) : $evidence
            );
        }
        $report->notChecked('hardlink entries (SEC004): zip archives do not carry hardlinks; tar files are checked when present');
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed> dump analysis for later rule domains
     */
    private function databaseRules(CheckReport $report, array $context): array
    {
        /** @var BackupSet $set */
        $set = $context['set'];
        $file = ($set->parts['db'] ?? [])[0] ?? null;
        if ($file === null) {
            $report->notChecked('database dump content: the db component is missing');

            return [];
        }
        if (str_ends_with($file, '.crypt')) {
            $this->emit($report, 'ARC010', Status::Unknown, 'database is encrypted by UpdraftPlus; it cannot be verified without the key');
            $report->notChecked('database dump content: encrypted');

            return [];
        }
        $analyzer = new DumpAnalyzer();
        try {
            if (str_ends_with($file, '.gz')) {
                if (self::magic($file) !== 'gzip') {
                    $this->emit($report, 'ARC014', Status::Fail, basename($file) . ' is named .gz but does not start with a gzip header');

                    return [];
                }
                GzipReader::stream($file, static function (string $chunk) use ($analyzer): void {
                    $analyzer->feed($chunk);
                });
                $this->emit($report, 'ARC005', Status::Pass, 'database gzip trailer matches the data');
            } else {
                $handle = fopen($file, 'rb');
                if ($handle === false) {
                    throw new ArchiveException('ARC015', 'cannot open database file: ' . basename($file));
                }
                while (!feof($handle)) {
                    $chunk = fread($handle, 262144);
                    if ($chunk === false) {
                        throw new ArchiveException('ARC015', 'cannot read database file: ' . basename($file));
                    }
                    if ($chunk === '') {
                        break;
                    }
                    $analyzer->feed($chunk);
                }
                fclose($handle);
                $report->notChecked('gzip trailer (ARC005): the dump is not gzipped');
            }
        } catch (ArchiveException $e) {
            $this->emit($report, $e->ruleId, Status::Fail, $e->getMessage());

            return [];
        }
        $sql = $analyzer->finish();
        $this->sqlRules($report, $sql, $context);
        // UpdraftPlus free sets normally carry neither core nor wp-config;
        // absence is expected and must not block a PASS.
        if (!($context['wpConfigFound'] ?? false)) {
            $report->notChecked('wp-config.php content: not in the set, which is normal for UpdraftPlus; a restore recreates it');
        }
        if (!($context['coreFound'] ?? false)) {
            $report->notChecked('WordPress core files: not in the set, which is normal for UpdraftPlus free backups');
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $sql
     * @param array<string, mixed> $context
     */
    private function sqlRules(CheckReport $report, array $sql, array $context): void
    {
        $bytes = is_int($sql['bytes'] ?? null) ? $sql['bytes'] : 0;
        $this->emit(
            $report,
            'SQL001',
            $bytes > 0 ? Status::Pass : Status::Fail,
            $bytes > 0 ? round($bytes / 1048576, 2) . ' MiB of SQL read' : 'database dump is empty'
        );
        $truncated = ($sql['truncated'] ?? false) === true;
        $this->emit(
            $report,
            'SQL002',
            $truncated ? Status::Fail : Status::Pass,
            $truncated ? 'dump ends in the middle of a statement; the database part is incomplete'
                : 'dump ends cleanly after a complete statement'
        );
        $unclosed = is_string($sql['unclosed'] ?? null) ? $sql['unclosed'] : '';
        $this->emit(
            $report,
            'SQL003',
            $unclosed === '' ? Status::Pass : Status::Fail,
            $unclosed === '' ? 'strings and comments are closed' : 'dump ends inside an unclosed ' . $unclosed
        );
        $endMarker = ($sql['endMarker'] ?? false) === true;
        $this->emit(
            $report,
            'SQL004',
            $endMarker ? Status::Pass : Status::Fail,
            $endMarker ? 'end-of-dump marker present' : 'no end-of-dump marker; the dump may be incomplete'
        );
        /** @var list<string> $missingCore */
        $missingCore = $sql['missingCore'] ?? [];
        /** @var list<string> $tables */
        $tables = $sql['tables'] ?? [];
        $this->emit(
            $report,
            'SQL005',
            $missingCore === [] ? Status::Pass : Status::Fail,
            $missingCore === [] ? count($tables) . ' tables, core WordPress tables present'
                : 'core WordPress tables missing from dump: ' . implode(', ', $missingCore)
        );
        /** @var list<string> $prefixes */
        $prefixes = $sql['prefixes'] ?? [];
        $this->emit(
            $report,
            'SQL006',
            count($prefixes) <= 1 ? Status::Pass : Status::Fail,
            count($prefixes) <= 1 ? 'one table prefix' : 'mixed table prefixes: ' . implode(', ', $prefixes)
        );
        /** @var list<string> $insertWithoutCreate */
        $insertWithoutCreate = $sql['insertWithoutCreate'] ?? [];
        $this->emit(
            $report,
            'SQL007',
            $insertWithoutCreate === [] ? Status::Pass : Status::Fail,
            $insertWithoutCreate === [] ? 'every inserted table is created'
                : 'inserts into tables never created: ' . implode(', ', $insertWithoutCreate)
        );
        /** @var list<string> $duplicateCreates */
        $duplicateCreates = $sql['duplicateCreates'] ?? [];
        $this->emit(
            $report,
            'SQL008',
            $duplicateCreates === [] ? Status::Pass : Status::Fail,
            $duplicateCreates === [] ? 'no table is created twice'
                : 'tables created more than once: ' . implode(', ', $duplicateCreates)
        );
        $usersRows = is_int($sql['usersRows'] ?? null) ? $sql['usersRows'] : 0;
        $this->emit(
            $report,
            'SQL009',
            $usersRows > 0 ? Status::Pass : Status::Fail,
            $usersRows > 0 ? $usersRows . ' user row(s) in the dump' : 'users table has no rows; nobody could log in'
        );
        $admin = ($sql['hasAdministrator'] ?? false) === true;
        $this->emit(
            $report,
            'SQL010',
            $admin ? Status::Pass : Status::Fail,
            $admin ? 'an administrator account exists' : 'no administrator capability found in usermeta'
        );
        /** @var array<string, string> $options */
        $options = $sql['options'] ?? [];
        $missingUrl = array_values(array_filter(
            ['siteurl', 'home'],
            static fn(string $name): bool => !isset($options[$name]) || $options[$name] === ''
        ));
        $this->emit(
            $report,
            'SQL011',
            $missingUrl === [] ? Status::Pass : Status::Fail,
            $missingUrl === [] ? 'siteurl and home options present'
                : 'missing site URL options: ' . implode(', ', $missingUrl)
        );
        $activePlugins = $options['active_plugins'] ?? null;
        $activeOk = $activePlugins !== null && SerializedCheck::isValid($activePlugins);
        $this->emit(
            $report,
            'SQL012',
            $activeOk ? Status::Pass : Status::Fail,
            $activePlugins === null ? 'active_plugins option is missing'
                : ($activeOk ? 'active_plugins option is valid serialized data' : 'active_plugins option is damaged')
        );
        $serializedBroken = is_int($sql['serializedBroken'] ?? null) ? $sql['serializedBroken'] : 0;
        $serializedChecked = is_int($sql['serializedChecked'] ?? null) ? $sql['serializedChecked'] : 0;
        $this->emit(
            $report,
            'SQL013',
            $serializedBroken === 0 ? Status::Pass : Status::Fail,
            $serializedBroken === 0 ? $serializedChecked . ' serialized option value(s) valid'
                : $serializedBroken . ' serialized option value(s) damaged'
        );
        /** @var list<string> $charsets */
        $charsets = $sql['charsets'] ?? [];
        $this->emit(
            $report,
            'SQL014',
            count($charsets) <= 1 ? Status::Pass : Status::Fail,
            count($charsets) <= 1 ? 'one character set' : 'mixed character sets: ' . implode(', ', $charsets)
        );
        /** @var list<string> $collations */
        $collations = $sql['collations'] ?? [];
        $knownCollations = ['utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8mb4_unicode_520_ci',
            'utf8_general_ci', 'utf8_unicode_ci', 'latin1_swedish_ci', 'utf8mb4_bin', 'utf8_bin'];
        $unknownCollations = array_values(array_diff($collations, $knownCollations));
        $this->emit(
            $report,
            'SQL015',
            $unknownCollations === [] ? Status::Pass : Status::Unknown,
            $unknownCollations === [] ? 'collations are widely supported'
                : 'collations that may need a newer database: ' . implode(', ', $unknownCollations)
        );
        $invalidUtf8 = is_int($sql['invalidUtf8Chunks'] ?? null) ? $sql['invalidUtf8Chunks'] : 0;
        $this->emit(
            $report,
            'SQL016',
            $invalidUtf8 === 0 ? Status::Pass : Status::Fail,
            $invalidUtf8 === 0 ? 'dump is valid UTF-8' : 'dump contains invalid UTF-8 bytes'
        );
        $config = $this->config();
        $packetLimit = is_int($config['maxPacketBytes'] ?? null) ? $config['maxPacketBytes'] : 67108864;
        $maxStatement = is_int($sql['maxStatementBytes'] ?? null) ? $sql['maxStatementBytes'] : 0;
        $this->emit(
            $report,
            'SQL017',
            $maxStatement <= $packetLimit ? Status::Pass : Status::Fail,
            'largest statement ' . number_format($maxStatement / 1048576, 2) . ' MiB, packet limit '
                . number_format($packetLimit / 1048576, 0) . ' MiB'
        );
        /** @var list<string> $engines */
        $engines = $sql['engines'] ?? [];
        $badEngines = array_values(array_diff($engines, ['innodb', 'myisam']));
        $this->emit(
            $report,
            'SQL018',
            $badEngines === [] ? Status::Pass : Status::Fail,
            $badEngines === [] ? 'storage engines are supported' : 'unsupported storage engines: ' . implode(', ', $badEngines)
        );
        /** @var list<string> $definers */
        $definers = $sql['definers'] ?? [];
        $this->emit(
            $report,
            'SQL019',
            $definers === [] ? Status::Pass : Status::Fail,
            $definers === [] ? 'no DEFINER clauses' : 'dump carries DEFINER clauses that need special privileges to restore'
        );
        /** @var list<string> $foreignKeys */
        $foreignKeys = $sql['foreignKeys'] ?? [];
        $missingFk = array_values(array_diff($foreignKeys, $tables));
        $this->emit(
            $report,
            'SQL020',
            $missingFk === [] ? Status::Pass : Status::Fail,
            $missingFk === [] ? 'foreign keys point at tables in the dump'
                : 'foreign keys point at missing tables: ' . implode(', ', $missingFk)
        );
        /** @var list<string> $collisions */
        $collisions = $sql['autoIncrementCollisions'] ?? [];
        $this->emit(
            $report,
            'SQL021',
            $collisions === [] ? Status::Pass : Status::Fail,
            $collisions === [] ? 'auto-increment values are ahead of inserted ids'
                : 'auto-increment collides with inserted ids in: ' . implode(', ', $collisions)
        );
        /** @var list<string> $viewsTriggers */
        $viewsTriggers = $sql['viewsTriggers'] ?? [];
        $this->emit(
            $report,
            'SQL022',
            $viewsTriggers === [] || $definers === [] ? Status::Pass : Status::Fail,
            $viewsTriggers === [] ? 'no views or triggers in the dump'
                : count($viewsTriggers) . ' view/trigger statement(s)' . ($definers === [] ? '' : ' with DEFINER clauses')
        );
        $multisite = ($sql['multisite'] ?? false) === true;
        /** @var list<string> $multisiteMissing */
        $multisiteMissing = $sql['multisiteMissing'] ?? [];
        $this->emit(
            $report,
            'SQL023',
            !$multisite || $multisiteMissing === [] ? Status::Pass : Status::Fail,
            !$multisite ? 'single-site tables'
                : ($multisiteMissing === [] ? 'multisite tables complete'
                    : 'multisite tables missing: ' . implode(', ', $multisiteMissing))
        );
        $this->dbVersionRule($report, $options, $context);
        /** @var list<string> $dangerous */
        $dangerous = $sql['dangerous'] ?? [];
        $this->emit(
            $report,
            'SQL025',
            $dangerous === [] ? Status::Pass : Status::Fail,
            $dangerous === [] ? 'no statements outside normal dump patterns'
                : 'dangerous statements in dump: ' . implode(', ', array_unique($dangerous))
        );
    }

    /**
     * @param array<string, string> $options
     * @param array<string, mixed> $context
     */
    private function dbVersionRule(CheckReport $report, array $options, array $context): void
    {
        /** @var array<string, string> $smallFiles */
        $smallFiles = $context['smallFiles'] ?? [];
        $coreDbVersion = null;
        foreach ($smallFiles as $content) {
            if (preg_match('/\$wp_db_version\s*=\s*(\d+)/', $content, $m) === 1) {
                $coreDbVersion = $m[1];
            }
        }
        $optionVersion = $options['db_version'] ?? null;
        if ($coreDbVersion === null || $optionVersion === null) {
            $report->notChecked('database version against core (SQL024): core version.php or db_version option not in the set');

            return;
        }
        $this->emit(
            $report,
            'SQL024',
            $coreDbVersion === $optionVersion ? Status::Pass : Status::Fail,
            'core db version ' . $coreDbVersion . ', database db_version ' . $optionVersion
        );
    }


    /** @param array<string, mixed> $context */
    private function fileRules(CheckReport $report, array $context): void
    {
        /** @var array<string, list<array{name: string, size: int, compressed: int, method: int, encrypted: bool, file: string}>> $entries */
        $entries = $context['entries'] ?? [];
        /** @var array<string, string> $smallFiles */
        $smallFiles = $context['smallFiles'] ?? [];
        /** @var array<string, mixed> $sql */
        $sql = $context['sql'] ?? [];
        /** @var array<string, string> $options */
        $options = $sql['options'] ?? [];
        $names = static fn(string $component): array => array_map(
            static fn(array $entry): string => $entry['name'],
            $entries[$component] ?? [],
        );
        $pluginNames = $names('plugins');
        $themeNames = $names('themes');
        $uploadNames = $names('uploads');

        /** @var list<string> $unreadable */
        $unreadable = $context['unreadable'] ?? [];
        $activePlugins = self::serializedStrings($options['active_plugins'] ?? '');
        $missingPlugins = array_values(array_filter(
            $activePlugins,
            static fn(string $plugin): bool => !in_array($plugin, $pluginNames, true)
        ));
        $this->emit(
            $report,
            'FILE001',
            in_array('plugins', $unreadable, true) ? Status::Unknown
            : ($missingPlugins === [] ? Status::Pass : Status::Fail),
            $activePlugins === [] ? 'no active plugins recorded'
                : ($missingPlugins === [] ? count($activePlugins) . ' active plugin(s) present'
                    : 'active plugins missing from archive: ' . implode(', ', $missingPlugins))
        );

        $stylesheet = $options['stylesheet'] ?? '';
        $themePresent = $stylesheet !== '' && in_array($stylesheet . '/style.css', $themeNames, true);
        $this->emit(
            $report,
            'FILE002',
            $stylesheet === '' || $themePresent ? Status::Pass : Status::Fail,
            $stylesheet === '' ? 'no active theme recorded'
                : ($themePresent ? 'active theme present' : 'active theme missing from archive: ' . $stylesheet)
        );

        $styleContent = $smallFiles['themes:' . $stylesheet . '/style.css'] ?? '';
        $parent = self::headerValue($styleContent, 'Template');
        $parentPresent = $parent === '' || in_array($parent . '/style.css', $themeNames, true);
        $this->emit(
            $report,
            'FILE003',
            $parentPresent ? Status::Pass : Status::Fail,
            $parent === '' ? 'active theme has no parent theme'
                : ($parentPresent ? 'parent theme present' : 'parent theme missing from archive: ' . $parent)
        );

        $pluginFolders = [];
        foreach ($pluginNames as $name) {
            $parts = explode('/', trim($name, '/'));
            if (count($parts) >= 2) {
                $pluginFolders[$parts[0]] = true;
            }
        }
        $headerless = [];
        foreach (array_keys($pluginFolders) as $folder) {
            $hasHeader = false;
            foreach ($smallFiles as $key => $content) {
                if (str_starts_with($key, 'plugins:' . $folder . '/')
                    && self::headerValue($content, 'Plugin Name') !== '') {
                    $hasHeader = true;
                }
            }
            if (!$hasHeader) {
                $headerless[] = $folder;
            }
        }
        $this->emit(
            $report,
            'FILE004',
            in_array('plugins', $unreadable, true) ? Status::Unknown
            : ($headerless === [] ? Status::Pass : Status::Fail),
            $headerless === [] ? 'plugin headers present'
                : 'plugin folders without a valid plugin header: ' . implode(', ', $headerless)
        );

        $themeName = self::headerValue($styleContent, 'Theme Name');
        $this->emit(
            $report,
            'FILE005',
            $stylesheet === '' || $themeName !== '' ? Status::Pass : Status::Fail,
            $stylesheet === '' ? 'no active theme recorded'
                : ($themeName !== '' ? 'theme stylesheet header present' : 'active theme style.css lacks a Theme Name header')
        );

        $dropIns = array_values(array_filter(
            $names('others'),
            static fn(string $name): bool => in_array(
                basename($name),
                ['advanced-cache.php', 'object-cache.php', 'db.php', 'sunrise.php'],
                true
            )
        ));
        $muCount = count($entries['mu-plugins'] ?? []);
        $this->emit(
            $report,
            'FILE006',
            Status::Pass,
            $muCount . ' must-use plugin file(s), ' . count($dropIns) . ' drop-in(s) in the set'
        );

        /** @var list<string> $attachmentPaths */
        $attachmentPaths = $sql['attachmentPaths'] ?? [];
        $missingAttachments = array_values(array_filter(
            $attachmentPaths,
            static fn(string $path): bool => !in_array($path, $uploadNames, true)
        ));
        $this->emit(
            $report,
            'FILE007',
            $missingAttachments === [] ? Status::Pass : Status::Fail,
            $attachmentPaths === [] ? 'no attachment files recorded in the database'
                : ($missingAttachments === [] ? count($attachmentPaths) . ' attachment file(s) present'
                    : 'attachments without files: ' . implode(', ', array_slice($missingAttachments, 0, 5)))
        );

        $orphanVariants = [];
        foreach ($uploadNames as $name) {
            if (preg_match('/^(.+)-\d+x\d+(\.[A-Za-z0-9]+)$/', $name, $m) === 1
                && !in_array($m[1] . $m[2], $uploadNames, true)) {
                $orphanVariants[] = $name;
            }
        }
        $this->emit(
            $report,
            'FILE008',
            $orphanVariants === [] ? Status::Pass : Status::Fail,
            $orphanVariants === [] ? 'image size variants have their originals'
                : 'image variants without originals: ' . implode(', ', array_slice($orphanVariants, 0, 5))
        );

        $emptyUploads = [];
        foreach ($entries['uploads'] ?? [] as $entry) {
            if ($entry['size'] === 0 && !str_ends_with($entry['name'], '/')) {
                $emptyUploads[] = $entry['name'];
            }
        }
        $this->emit(
            $report,
            'FILE009',
            $emptyUploads === [] ? Status::Pass : Status::Fail,
            $emptyUploads === [] ? 'no empty upload files' : 'empty upload files: ' . implode(', ', $emptyUploads)
        );

        $parseFailures = [];
        foreach ($smallFiles as $key => $content) {
            if (!str_ends_with($key, '.php')) {
                continue;
            }
            try {
                $tokens = token_get_all($content, TOKEN_PARSE);
                unset($tokens);
            } catch (\ParseError) {
                $parseFailures[] = substr($key, strpos($key, ':') + 1);
            }
        }
        $this->emit(
            $report,
            'FILE010',
            $parseFailures === [] ? Status::Pass : Status::Fail,
            $parseFailures === [] ? 'PHP files parse cleanly (parsed, never executed on the host)'
                : 'PHP files that do not parse: ' . implode(', ', array_slice($parseFailures, 0, 5))
        );

        $phpUploads = array_values(array_filter(
            $uploadNames,
            static fn(string $name): bool => str_ends_with(strtolower($name), '.php')
        ));
        $this->emit(
            $report,
            'FILE011',
            $phpUploads === [] ? Status::Pass : Status::Fail,
            $phpUploads === [] ? 'no PHP files in uploads'
                : 'PHP files inside uploads: ' . implode(', ', array_slice($phpUploads, 0, 5))
        );

        $junk = [];
        foreach ($entries as $componentEntries) {
            foreach ($componentEntries as $entry) {
                if (preg_match('#(^|/)(cache|backup|backups)/#', $entry['name']) === 1
                    || preg_match('/\.(sql|sql\.gz|wpress|daf)$/', $entry['name']) === 1) {
                    $junk[] = $entry['name'];
                }
            }
        }
        $this->emit(
            $report,
            'FILE012',
            $junk === [] ? Status::Pass : Status::Fail,
            $junk === [] ? 'no cache or old backup files inside the backup'
                : 'cache or old backup files backed up: ' . implode(', ', array_slice($junk, 0, 5))
        );

        $nested = [];
        foreach ($entries as $componentEntries) {
            foreach ($componentEntries as $entry) {
                if (preg_match('/\.(zip|tar|tar\.gz|tgz|rar|7z)$/', strtolower($entry['name'])) === 1) {
                    $nested[] = $entry['name'];
                }
            }
        }
        $this->emit(
            $report,
            'FILE013',
            $nested === [] ? Status::Pass : Status::Fail,
            $nested === [] ? 'no archives nested inside the backup'
                : 'archives nested inside the backup: ' . implode(', ', array_slice($nested, 0, 5))
        );

        $emptyFolders = [];
        foreach (['plugins', 'themes', 'uploads'] as $component) {
            $files = array_filter(
                $entries[$component] ?? [],
                static fn(array $entry): bool => !str_ends_with($entry['name'], '/')
            );
            if (isset($context['set']) && $context['set'] instanceof BackupSet
                && isset($context['set']->parts[$component]) && $files === []) {
                $emptyFolders[] = $component;
            }
        }
        $this->emit(
            $report,
            'FILE014',
            $emptyFolders === [] ? Status::Pass : Status::Fail,
            $emptyFolders === [] ? 'required folders hold files'
                : 'required folders are empty: ' . implode(', ', $emptyFolders)
        );

        $wpConfig = ($context['wpConfigFound'] ?? false) === true;
        $core = ($context['coreFound'] ?? false) === true;
        $this->emit(
            $report,
            'FILE015',
            Status::Pass,
            'wp-config.php ' . ($wpConfig ? 'present (contents not reported)' : 'absent, normal for UpdraftPlus')
            . '; WordPress core ' . ($core ? 'present' : 'absent, normal for UpdraftPlus free backups')
        );
    }

    /** @return list<string> */
    private static function serializedStrings(string $value): array
    {
        if (!SerializedCheck::isValid($value)) {
            return [];
        }
        preg_match_all('/s:\d+:"([^"]*)";/', $value, $matches);

        return $matches[1];
    }

    private static function headerValue(string $content, string $header): string
    {
        return preg_match('/' . preg_quote($header, '/') . ':\s*(.+)/', substr($content, 0, 8192), $m) === 1
            ? trim($m[1]) : '';
    }

    /** @param array<string, mixed> $context */
    private function environmentRules(CheckReport $report, array $context): void
    {
        $config = $this->config();
        $target = is_array($config['target'] ?? null) ? $config['target'] : [];
        if ($target === []) {
            $report->notChecked('restore environment fit (ENV001-ENV008): no target environment in the config');

            return;
        }
        /** @var array<string, string> $smallFiles */
        $smallFiles = $context['smallFiles'] ?? [];
        /** @var array<string, mixed> $sql */
        $sql = $context['sql'] ?? [];
        /** @var array<string, string> $options */
        $options = $sql['options'] ?? [];

        $requiredPhp = '';
        foreach ($smallFiles as $content) {
            $candidate = self::headerValue($content, 'Requires PHP');
            if ($candidate !== '' && ($requiredPhp === '' || version_compare($candidate, $requiredPhp, '>'))) {
                $requiredPhp = $candidate;
            }
        }
        $targetPhp = is_string($target['phpVersion'] ?? null) ? $target['phpVersion'] : '';
        $this->emit(
            $report,
            'ENV001',
            $targetPhp === '' || $requiredPhp === '' ? Status::Unknown
                : (version_compare($targetPhp, $requiredPhp, '>=') ? Status::Pass : Status::Fail),
            'target PHP ' . ($targetPhp ?: 'unknown') . ', backup requires PHP ' . ($requiredPhp ?: 'unknown')
        );

        $coreVersion = '';
        foreach ($smallFiles as $content) {
            if (preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', $content, $m) === 1) {
                $coreVersion = $m[1];
            }
        }
        $targetWp = is_string($target['wordpressVersion'] ?? null) ? $target['wordpressVersion'] : '';
        $this->emit(
            $report,
            'ENV002',
            $targetWp === '' || $coreVersion === '' ? Status::Unknown
                : (version_compare($targetWp, $coreVersion, '>=') ? Status::Pass : Status::Fail),
            'target WordPress ' . ($targetWp ?: 'unknown') . ', backup core ' . ($coreVersion ?: 'not in the set')
        );

        $serverVersion = is_string($sql['serverVersion'] ?? null) ? $sql['serverVersion'] : '';
        $targetMysql = is_string($target['mysqlVersion'] ?? null) ? $target['mysqlVersion'] : '';
        $this->emit(
            $report,
            'ENV003',
            $targetMysql === '' || $serverVersion === '' ? Status::Unknown
                : (version_compare($targetMysql, $serverVersion, '>=') ? Status::Pass : Status::Fail),
            'target database ' . ($targetMysql ?: 'unknown') . ', dump made on ' . ($serverVersion ?: 'unknown')
        );

        $extensions = is_array($target['extensions'] ?? null) ? $target['extensions'] : null;
        $needed = ['json', 'zlib', 'mysqli', 'curl', 'mbstring'];
        $missingExtensions = $extensions === null ? []
            : array_values(array_diff($needed, array_map(static fn(mixed $e): string => strtolower(is_string($e) ? $e : ''), $extensions)));
        $this->emit(
            $report,
            'ENV004',
            $extensions === null ? Status::Unknown : ($missingExtensions === [] ? Status::Pass : Status::Fail),
            $extensions === null ? 'target PHP extensions unknown'
                : ($missingExtensions === [] ? 'target has the usual WordPress extensions'
                    : 'target lacks extensions: ' . implode(', ', $missingExtensions))
        );

        $targetMultisite = $target['multisite'] ?? null;
        $backupMultisite = ($sql['multisite'] ?? false) === true;
        $this->emit(
            $report,
            'ENV005',
            !is_bool($targetMultisite) ? Status::Unknown
                : ($targetMultisite === $backupMultisite ? Status::Pass : Status::Fail),
            'backup is ' . ($backupMultisite ? 'multisite' : 'single-site')
                . ', target is ' . (is_bool($targetMultisite) ? ($targetMultisite ? 'multisite' : 'single-site') : 'unknown')
        );

        $neededBytes = 0;
        /** @var list<array{file: string, component: string, entries: list<string>, uncompressedBytes: int}> $archives */
        $archives = $context['archives'] ?? [];
        foreach ($archives as $archive) {
            $neededBytes += $archive['uncompressedBytes'];
        }
        $diskFree = is_int($target['diskFreeBytes'] ?? null) ? $target['diskFreeBytes'] : null;
        $this->emit(
            $report,
            'ENV006',
            $diskFree === null ? Status::Unknown : ($diskFree >= $neededBytes ? Status::Pass : Status::Fail),
            'restore needs about ' . number_format($neededBytes / 1048576, 1) . ' MiB uncompressed'
                . ($diskFree === null ? '' : ', target free ' . number_format($diskFree / 1048576, 1) . ' MiB')
        );

        $maxStatement = is_int($sql['maxStatementBytes'] ?? null) ? $sql['maxStatementBytes'] : 0;
        $memory = is_int($target['memoryBytes'] ?? null) ? $target['memoryBytes'] : null;
        $this->emit(
            $report,
            'ENV007',
            $memory === null ? Status::Unknown : ($memory >= $maxStatement * 2 ? Status::Pass : Status::Fail),
            'largest dump statement ' . number_format($maxStatement / 1048576, 2) . ' MiB'
        );

        $targetUrl = is_string($target['siteUrl'] ?? null) ? $target['siteUrl'] : '';
        $siteUrl = $options['siteurl'] ?? '';
        $this->emit(
            $report,
            'ENV008',
            $targetUrl === '' || $siteUrl === '' ? Status::Unknown
                : (rtrim($targetUrl, '/') === rtrim($siteUrl, '/') ? Status::Pass : Status::Fail),
            $targetUrl === '' ? 'target site URL unknown'
                : (rtrim($targetUrl, '/') === rtrim($siteUrl, '/') ? 'site URL matches the target'
                    : 'site URL differs from the target; a search-replace is needed after restore')
        );
    }


    /** @param array<string, mixed> $context */
    private function passwordRule(CheckReport $report, array $context): void
    {
        $password = $this->options['password'] ?? null;
        if (!is_string($password) || $password === '') {
            $report->notChecked('archive password correctness (ARC011): no password was given');

            return;
        }
        /** @var BackupSet $set */
        $set = $context['set'];
        $encryptedFiles = [];
        foreach ($set->parts as $component => $files) {
            if ($component === 'db') {
                continue;
            }
            foreach ($files as $file) {
                try {
                    foreach (ZipReader::open($file)->entries() as $entry) {
                        if ($entry->isEncrypted()) {
                            $encryptedFiles[] = $file;
                            break;
                        }
                    }
                } catch (ArchiveException) {
                    // Already reported by the archive rules.
                }
            }
        }
        if ($encryptedFiles === []) {
            $this->emit($report, 'ARC011', Status::Pass, 'no encrypted entries need the password');

            return;
        }
        if (!class_exists(\ZipArchive::class)) {
            $this->emit(
                $report,
                'ARC011',
                Status::Unknown,
                'ext-zip is missing, so the password cannot be tested on this machine'
            );

            return;
        }
        foreach ($encryptedFiles as $file) {
            $zip = new \ZipArchive();
            if ($zip->open($file) !== true) {
                $this->emit($report, 'ARC011', Status::Unknown, 'cannot open ' . basename($file) . ' to test the password');

                return;
            }
            $zip->setPassword($password);
            $readable = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stream = $zip->getStreamIndex($i);
                if ($stream !== false) {
                    $readable = fread($stream, 1) !== false;
                    fclose($stream);
                    break;
                }
            }
            $zip->close();
            if (!$readable) {
                $this->emit($report, 'ARC011', Status::Fail, 'the given password does not open ' . basename($file));

                return;
            }
        }
        $this->emit($report, 'ARC011', Status::Pass, 'the given password opens the encrypted entries');
    }


    private function profile(): string
    {
        $profile = $this->options['profile'] ?? null;

        return is_string($profile) ? $profile : 'standard';
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $config = $this->options['config'] ?? null;
        if (!is_array($config)) {
            return [];
        }
        $typed = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $typed[$key] = $value;
            }
        }

        return $typed;
    }

    /** @return list<string> */
    private function rulePatterns(string $key): array
    {
        $patterns = $this->options[$key] ?? null;
        if (!is_array($patterns)) {
            return [];
        }

        return array_values(array_filter($patterns, is_string(...)));
    }

    private function emit(CheckReport $report, string $ruleId, Status $status, string $evidence): void
    {
        $only = $this->rulePatterns('only');
        $skip = $this->rulePatterns('skip');
        if ($only !== [] && !self::matches($ruleId, $only)) {
            return;
        }
        if (self::matches($ruleId, $skip)) {
            $report->notChecked($ruleId . ': skipped by option');

            return;
        }
        $report->rule($ruleId, $status, $evidence);
    }

    /** @param list<string> $patterns rule IDs or domain prefixes */
    private static function matches(string $ruleId, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $pattern = strtoupper(trim($pattern));
            if ($pattern === $ruleId || $pattern === substr($ruleId, 0, 3)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function splitGaps(BackupSet $set): array
    {
        $format = new UpdraftPlusFormat();
        $gaps = [];
        foreach ($set->parts as $component => $files) {
            $indexes = [];
            foreach ($files as $file) {
                $parsed = $format->parseFileName(basename($file));
                $indexes[] = $parsed[2] ?? 1;
            }
            sort($indexes);
            for ($expected = 1; $indexes !== [] && $expected <= max($indexes); $expected++) {
                if (!in_array($expected, $indexes, true)) {
                    $gaps[] = $component . ' part ' . $expected;
                }
            }
        }

        return $gaps;
    }
}
