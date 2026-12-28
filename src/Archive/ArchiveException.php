<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Archive;

use RuntimeException;

/** Archive damage carrying the rule that describes it. */
final class ArchiveException extends RuntimeException
{
    public function __construct(
        public readonly string $ruleId,
        string $message,
    ) {
        parent::__construct($message);
    }
}
