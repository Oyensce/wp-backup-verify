<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

use Oyensce\WpBackupVerify\Engine\Finding;
use Oyensce\WpBackupVerify\Engine\Severity;
use Oyensce\WpBackupVerify\Rule\Catalog;

final class CheckReport
{
    /** @var list<array{name: string, status: Status, detail: string, id: string, severity: string, remedy: string}> */
    public array $checks = [];

    /** @var list<string> */
    public array $notChecked = [];

    public float $durationSeconds = 0.0;

    /** Findings at or above this severity decide the final status. */
    public Severity $failOn = Severity::Warning;

    public function __construct(
        public readonly string $format,
        public readonly string $subject,
    ) {}

    public function add(string $name, Status $status, string $detail): void
    {
        $this->checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail,
            'id' => '', 'severity' => Severity::Warning->value, 'remedy' => ''];
    }

    public function addFinding(Finding $finding): void
    {
        $definition = Catalog::find($finding->ruleId);
        $this->checks[] = [
            'name' => $finding->ruleId . ' ' . ($definition === null ? '' : $definition->title),
            'status' => $finding->status,
            'detail' => $finding->evidence,
            'id' => $finding->ruleId,
            'severity' => $finding->severity->value,
            'remedy' => $finding->remedy,
        ];
    }

    /** Record a rule outcome using its catalog severity and remedy. */
    public function rule(string $ruleId, Status $status, string $evidence): void
    {
        $definition = Catalog::find($ruleId);
        $this->addFinding(new Finding(
            $ruleId,
            $definition === null ? Severity::Warning : $definition->severity,
            $status,
            $evidence,
            $status === Status::Pass || $definition === null ? '' : $definition->remedy,
        ));
    }

    public function notChecked(string $item): void
    {
        if (!in_array($item, $this->notChecked, true)) {
            $this->notChecked[] = $item;
        }
    }

    public function status(): Status
    {
        $status = Status::Pass;
        $decided = false;
        foreach ($this->checks as $check) {
            $severity = Severity::tryFrom($check['severity']) ?? Severity::Warning;
            if ($severity->rank() < $this->failOn->rank()) {
                continue;
            }
            $decided = true;
            if ($check['status'] === Status::Fail) {
                return Status::Fail;
            }
            if ($check['status'] === Status::Unknown) {
                $status = Status::Unknown;
            }
        }

        return $decided ? $status : Status::Unknown;
    }

    /** @return list<array{name: string, status: Status, detail: string, id: string, severity: string, remedy: string}> worst first */
    public function sortedChecks(): array
    {
        $checks = $this->checks;
        $statusRank = [Status::Fail->value => 3, Status::Unknown->value => 2, Status::Pass->value => 1];
        usort($checks, static function (array $a, array $b) use ($statusRank): int {
            $byStatus = $statusRank[$b['status']->value] <=> $statusRank[$a['status']->value];
            if ($byStatus !== 0) {
                return $byStatus;
            }
            $severityA = Severity::tryFrom($a['severity'])?->rank() ?? 0;
            $severityB = Severity::tryFrom($b['severity'])?->rank() ?? 0;

            return $severityB <=> $severityA;
        });

        return $checks;
    }
}
