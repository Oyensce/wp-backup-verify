<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Report;

use Oyensce\WpBackupVerify\Verify\CheckReport;
use Oyensce\WpBackupVerify\Verify\Status;

final class JunitReporter
{
    public function render(CheckReport $report, string $level): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $failures = 0;
        $skipped = 0;
        $cases = '';
        foreach ($report->sortedChecks() as $check) {
            $cases .= '  <testcase classname="wp-backup-verify.' . $escape($level) . '" name="'
                . $escape($check['name']) . '">';
            if ($check['status'] === Status::Fail) {
                $failures++;
                $cases .= '<failure message="' . $escape($check['detail']) . '">'
                    . $escape($check['detail'] . ' ' . $check['remedy']) . '</failure>';
            } elseif ($check['status'] === Status::Unknown) {
                $skipped++;
                $cases .= '<skipped message="' . $escape($check['detail']) . '"/>';
            }
            $cases .= "</testcase>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<testsuite name="wp-backup-verify ' . $escape($level) . '" tests="'
            . count($report->checks) . '" failures="' . $failures . '" skipped="' . $skipped . '">' . "\n"
            . $cases . "</testsuite>\n";
    }
}
