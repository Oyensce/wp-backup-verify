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
    private const SMALL_FILE_BYTES = 65536;

    /**
     * @param array{profile?: string, only?: list<string>, skip?: list<string>,
     *              maxSizeBytes?: int, password?: ?string, config?: array<string, mixed>} $options
     */
    public function __construct(private readonly array $options = []) {}

    public function verifyFolder(string $folder): CheckReport
    {
        $started = microtime(true);
        $scan = (new SetDiscovery())->scan($folder);
        $set = $scan['sets'] === [] ? null : $scan['sets'][array_key_last($scan['sets'])];
        if ($set === null) {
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
        $report->notChecked('whether the restored site runs: that is what the drill level tests');
        $report->notChecked('plugin and theme code quality, malware, and data correctness inside rows');
        if (($this->options['profile'] ?? 'standard') === 'quick') {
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
        $coreFound = isset($set->parts['wpcore']);
        $quick = ($this->options['profile'] ?? 'standard') === 'quick';
        $maxSize = $this->options['maxSizeBytes'] ?? 0;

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
                        && $entry->uncompressedBytes <= self::SMALL_FILE_BYTES;
                    if ($quick && !$wantContent) {
                        continue;
                    }
                    $content = '';
                    try {
                        $zip->readEntry($entry, static function (string $chunk) use (&$content, $wantContent): void {
                            if ($wantContent && strlen($content) < self::SMALL_FILE_BYTES) {
                                $content .= $chunk;
                            }
                        }, self::MAX_ENTRY_BYTES);
                    } catch (ArchiveException $e) {
                        $errors[] = ['ruleId' => $e->ruleId, 'evidence' => $e->getMessage() . ' in ' . basename($file)];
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
        ];
    }

    private static function wantsContent(string $component, string $name): bool
    {
        if (str_ends_with($name, 'style.css') || basename($name) === 'version.php') {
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
            'ARC012' => 'entry names are valid UTF-8', 'ARC013' => 'no archive needs ZIP64',
            'ARC014' => 'file extensions match their content', 'ARC015' => 'every archive could be read',
        ];
        foreach ($passEvidence as $ruleId => $evidence) {
            if (isset($byRule[$ruleId])) {
                $status = $ruleId === 'ARC010' ? Status::Unknown : Status::Fail;
                $this->emit($report, $ruleId, $status, implode('; ', array_slice($byRule[$ruleId], 0, 5)));
            } elseif ($ruleId !== 'ARC004' || ($this->options['profile'] ?? 'standard') !== 'quick') {
                $this->emit($report, $ruleId, Status::Pass, $evidence);
            }
        }
        if (($this->options['password'] ?? null) === null) {
            $report->notChecked('archive password correctness (ARC011): no password was given');
        }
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
        $config = $this->options['config'] ?? [];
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

    private function emit(CheckReport $report, string $ruleId, Status $status, string $evidence): void
    {
        $only = $this->options['only'] ?? [];
        $skip = $this->options['skip'] ?? [];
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
