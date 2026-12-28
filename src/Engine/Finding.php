<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Engine;

use Oyensce\WpBackupVerify\Verify\Status;

/** One rule outcome: what was found, how bad it is, and how to fix it. */
final readonly class Finding
{
    public function __construct(
        public string $ruleId,
        public Severity $severity,
        public Status $status,
        public string $evidence,
        public string $remedy,
    ) {}
}
