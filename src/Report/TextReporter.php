<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Report;

use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;

final class TextReporter
{
    public function render(CheckReport $report, string $level): string
    {
        $lines = [
            'wp-backup-verify ' . $level . ': ' . $report->subject . ' (format: ' . $report->format . ')',
        ];
        foreach ($report->sortedChecks() as $check) {
            $lines[] = '[' . $check['status']->value . '] ' . $check['name'] . ': ' . $check['detail'];
            if ($check['status'] !== Status::Pass && $check['remedy'] !== '') {
                $lines[] = '  Fix: ' . $check['remedy'];
            }
        }
        foreach ($report->notChecked as $item) {
            $lines[] = 'Not checked: ' . $item;
        }
        $status = $report->status();
        $lines[] = 'Result: ' . $status->value . match ($status) {
            Status::Pass => $level === 'drill'
                ? ' - the backup restored and responded in the drill container, within what was tested.'
                : ' - the set is complete and undamaged as far as reading it can tell. This does not prove a restore will succeed; run drill for that.',
            Status::Fail => ' - do not rely on this backup. Make a new backup and verify it.',
            Status::Unknown => ' - this backup could not be fully verified; treat it as unproven.',
        };
        $lines[] = 'Duration: ' . number_format($report->durationSeconds, 2) . 's';

        return implode("\n", $lines) . "\n";
    }
}
