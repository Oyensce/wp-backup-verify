<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Discovery;

use Oyensce\WpBackupVerify\Format\BackupFormat;
use Oyensce\WpBackupVerify\Format\UpdraftPlusFormat;

/** Groups a folder's files into backup sets. Reads names and sizes only. */
final class SetDiscovery
{
    public function __construct(private readonly BackupFormat $format = new UpdraftPlusFormat()) {}

    /**
     * @return array{sets: list<BackupSet>, unknownFiles: list<string>,
     *               foreignFiles: list<string>, logFiles: list<string>}
     */
    public function scan(string $folder): array
    {
        $grouped = [];
        $duplicates = [];
        $unknown = [];
        $foreign = [];
        $logs = [];
        foreach (scandir($folder) ?: [] as $name) {
            $path = $folder . '/' . $name;
            if ($name === '.' || $name === '..' || !is_file($path)) {
                continue;
            }
            if (str_ends_with($name, '.wpress') || str_ends_with($name, '.daf')
                || str_ends_with($name, 'installer.php') || str_ends_with($name, '.tar')
                || str_ends_with($name, '.tar.gz')) {
                $foreign[] = $name;
                continue;
            }
            if (str_ends_with($name, '.log') || str_contains($name, 'log.')) {
                $logs[] = $path;
                continue;
            }
            $parsed = $this->format->parseFileName($name);
            if ($parsed === null) {
                $unknown[] = $name;
                continue;
            }
            [$prefix, $component, $index] = $parsed;
            if (isset($grouped[$prefix][$component][$index])) {
                $duplicates[$prefix][] = $name;
                continue;
            }
            $grouped[$prefix][$component][$index] = $path;
        }
        ksort($grouped);
        $sets = [];
        foreach ($grouped as $prefix => $components) {
            $parts = [];
            foreach ($components as $component => $files) {
                ksort($files);
                $parts[$component] = array_values($files);
            }
            $sets[] = new BackupSet($prefix, $parts, $duplicates[$prefix] ?? []);
        }

        return ['sets' => $sets, 'unknownFiles' => $unknown, 'foreignFiles' => $foreign, 'logFiles' => $logs];
    }

    /** The newest set, or null. Prefixes start with the backup date. */
    public function newest(string $folder): ?BackupSet
    {
        $sets = $this->scan($folder)['sets'];

        return $sets === [] ? null : $sets[array_key_last($sets)];
    }
}
