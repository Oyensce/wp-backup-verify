<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

final class CheckReport
{
    /** @var list<array{name: string, status: Status, detail: string}> */
    public array $checks = [];

    /** @var list<string> */
    public array $notChecked = [];

    public function __construct(
        public readonly string $format,
        public readonly string $subject,
    ) {}

    public function add(string $name, Status $status, string $detail): void
    {
        $this->checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
    }

    public function notChecked(string $item): void
    {
        $this->notChecked[] = $item;
    }

    public function status(): Status
    {
        $status = Status::Pass;
        foreach ($this->checks as $check) {
            if ($check['status'] === Status::Fail) {
                return Status::Fail;
            }
            if ($check['status'] === Status::Unknown) {
                $status = Status::Unknown;
            }
        }

        return $this->checks === [] ? Status::Unknown : $status;
    }
}
