<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Drill;

final class SystemProcessRunner implements ProcessRunner
{
    public function run(array $command, ?string $stdinFile = null, int $timeoutSeconds = 600): array
    {
        $descriptors = [
            0 => $stdinFile === null ? ['pipe', 'r'] : ['file', $stdinFile, 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['exitCode' => 127, 'stdout' => '', 'stderr' => 'could not start: ' . $command[0]];
        }
        if ($stdinFile === null) {
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = time() + $timeoutSeconds;
        $exitCode = 1;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $state = proc_get_status($process);
            if (!$state['running']) {
                $exitCode = $state['exitcode'];
                break;
            }
            if (time() > $deadline) {
                proc_terminate($process, 9);
                $exitCode = 124;
                $stderr .= "\ntimed out after {$timeoutSeconds} seconds";
                break;
            }
            usleep(50000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
