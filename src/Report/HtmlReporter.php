<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Report;

use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;

/** One self-contained HTML file: no scripts, no external assets, all escaped. */
final class HtmlReporter
{
    public function render(CheckReport $report, string $level): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $status = $report->status();
        $rows = '';
        foreach ($report->sortedChecks() as $check) {
            $rows .= '<tr class="' . strtolower($check['status']->value) . '"><td>'
                . $escape($check['status']->value) . '</td><td>' . $escape($check['name'])
                . '</td><td>' . $escape($check['severity']) . '</td><td>' . $escape($check['detail'])
                . ($check['remedy'] !== '' && $check['status'] !== Status::Pass
                    ? '<br><strong>Fix:</strong> ' . $escape($check['remedy']) : '')
                . "</td></tr>\n";
        }
        $notChecked = '';
        foreach ($report->notChecked as $item) {
            $notChecked .= '<li>' . $escape($item) . "</li>\n";
        }
        $verdict = match ($status) {
            Status::Pass => 'This backup is complete and undamaged as far as reading it can tell. That does not prove a restore will succeed; run the drill for that.',
            Status::Fail => 'Do not rely on this backup. Make a new backup and verify it.',
            Status::Unknown => 'This backup could not be fully verified. Treat it as unproven.',
        };

        return '<!DOCTYPE html>' . "\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . '<title>wp-backup-verify ' . $escape($level) . ' report</title>' . "\n"
            . '<style>body{font-family:system-ui,sans-serif;margin:2rem;color:#111}'
            . 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #ccc;padding:.4rem;text-align:left;vertical-align:top}'
            . '.fail{background:#fde8e8}.unknown{background:#fff4d6}.pass{background:#e9f7ee}</style>'
            . "\n</head>\n<body>\n"
            . '<h1>Backup ' . $escape($level) . ': ' . $escape($status->value) . "</h1>\n"
            . '<p>' . $escape($verdict) . "</p>\n"
            . '<p>Subject: ' . $escape($report->subject) . ' (format: ' . $escape($report->format)
            . '), duration ' . number_format($report->durationSeconds, 2) . "s</p>\n"
            . "<table>\n<tr><th>Status</th><th>Rule</th><th>Severity</th><th>Evidence</th></tr>\n"
            . $rows . "</table>\n"
            . ($notChecked !== '' ? "<h2>Not checked</h2>\n<ul>\n" . $notChecked . "</ul>\n" : '')
            . "</body>\n</html>\n";
    }
}
