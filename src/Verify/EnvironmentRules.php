<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

use Closure;

/**
 * ENV001-ENV008: does the backup fit the target environment in the config?
 * Split out of Verifier by rule family (see issue #29); behavior unchanged.
 */
final class EnvironmentRules
{
    /**
     * @param array<string, mixed> $config
     * @param Closure(CheckReport, string, Status, string): void $emit
     */
    public function __construct(
        private readonly array $config,
        private readonly Closure $emit,
    ) {}

    /** @param array<string, mixed> $context */
    public function check(CheckReport $report, array $context): void
    {
        $config = $this->config;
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
            $candidate = WordPressHeader::value($content, 'Requires PHP');
            if ($candidate !== '' && ($requiredPhp === '' || version_compare($candidate, $requiredPhp, '>'))) {
                $requiredPhp = $candidate;
            }
        }
        $targetPhp = is_string($target['phpVersion'] ?? null) ? $target['phpVersion'] : '';
        ($this->emit)(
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
        ($this->emit)(
            $report,
            'ENV002',
            $targetWp === '' || $coreVersion === '' ? Status::Unknown
                : (version_compare($targetWp, $coreVersion, '>=') ? Status::Pass : Status::Fail),
            'target WordPress ' . ($targetWp ?: 'unknown') . ', backup core ' . ($coreVersion ?: 'not in the set')
        );

        $serverVersion = is_string($sql['serverVersion'] ?? null) ? $sql['serverVersion'] : '';
        $targetMysql = is_string($target['mysqlVersion'] ?? null) ? $target['mysqlVersion'] : '';
        ($this->emit)(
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
        ($this->emit)(
            $report,
            'ENV004',
            $extensions === null ? Status::Unknown : ($missingExtensions === [] ? Status::Pass : Status::Fail),
            $extensions === null ? 'target PHP extensions unknown'
                : ($missingExtensions === [] ? 'target has the usual WordPress extensions'
                    : 'target lacks extensions: ' . implode(', ', $missingExtensions))
        );

        $targetMultisite = $target['multisite'] ?? null;
        $backupMultisite = ($sql['multisite'] ?? false) === true;
        ($this->emit)(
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
        ($this->emit)(
            $report,
            'ENV006',
            $diskFree === null ? Status::Unknown : ($diskFree >= $neededBytes ? Status::Pass : Status::Fail),
            'restore needs about ' . number_format($neededBytes / 1048576, 1) . ' MiB uncompressed'
                . ($diskFree === null ? '' : ', target free ' . number_format($diskFree / 1048576, 1) . ' MiB')
        );

        $maxStatement = is_int($sql['maxStatementBytes'] ?? null) ? $sql['maxStatementBytes'] : 0;
        $memory = is_int($target['memoryBytes'] ?? null) ? $target['memoryBytes'] : null;
        ($this->emit)(
            $report,
            'ENV007',
            $memory === null ? Status::Unknown : ($memory >= $maxStatement * 2 ? Status::Pass : Status::Fail),
            'largest dump statement ' . number_format($maxStatement / 1048576, 2) . ' MiB'
        );

        $targetUrl = is_string($target['siteUrl'] ?? null) ? $target['siteUrl'] : '';
        $siteUrl = $options['siteurl'] ?? '';
        ($this->emit)(
            $report,
            'ENV008',
            $targetUrl === '' || $siteUrl === '' ? Status::Unknown
                : (rtrim($targetUrl, '/') === rtrim($siteUrl, '/') ? Status::Pass : Status::Fail),
            $targetUrl === '' ? 'target site URL unknown'
                : (rtrim($targetUrl, '/') === rtrim($siteUrl, '/') ? 'site URL matches the target'
                    : 'site URL differs from the target; a search-replace is needed after restore')
        );
    }
}
