<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Rule;

use Oyensce\WpBackupVerify\Engine\Severity;

final readonly class RuleDefinition
{
    public function __construct(
        public string $id,
        public string $domain,
        public Severity $severity,
        public string $title,
        public string $remedy,
        public string $explanation,
        public bool $implemented,
    ) {}
}
