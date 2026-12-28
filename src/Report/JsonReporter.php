<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Report;

use Oyensce\WpBackupVerify\Verify\CheckReport;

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
            'checks' => array_map(
                static fn(array $check): array => [
                    'name' => $check['name'],
                    'status' => $check['status']->value,
                    'detail' => $check['detail'],
                ],
                $report->checks,
            ),
            'not_checked' => $report->notChecked,
        ];

        return json_encode($data, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
