<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Report;

use Oyensce\WpBackupVerify\Verify\CheckReport;

/** JSON report. Schema documented in docs/report-schema.md. */
final class JsonReporter
{
    public function render(CheckReport $report, string $level): string
    {
        $data = [
            'tool' => 'wp-backup-verify',
            'level' => $level,
            'format' => $report->format,
            'subject' => $report->subject,
            'status' => $report->status()->value,
            'duration_seconds' => round($report->durationSeconds, 3),
            'checks' => array_map(
                static fn(array $check): array => [
                    'id' => $check['id'],
                    'name' => $check['name'],
                    'severity' => $check['severity'],
                    'status' => $check['status']->value,
                    'evidence' => $check['detail'],
                    'detail' => $check['detail'],
                    'remedy' => $check['remedy'],
                ],
                $report->sortedChecks(),
            ),
            'not_checked' => $report->notChecked,
        ];

        return json_encode($data, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
