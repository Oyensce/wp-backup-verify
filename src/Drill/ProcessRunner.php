<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Drill;

interface ProcessRunner
{
    /**
     * @param list<string> $command argument list, never a shell string
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function run(array $command, ?string $stdinFile = null, int $timeoutSeconds = 600): array;
}
