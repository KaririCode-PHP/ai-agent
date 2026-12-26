<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use Closure;

/** Disposable synthetic worker terminated by SIGKILL; never a real task. */
final class CheckpointProcessCrash
{
    /** @param Closure(): void $work */
    public static function run(Closure $work): void
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Could not start the process-death proof.');
        }
        if ($pid === 0) {
            try {
                $work();
                self::terminate();
            } catch (\Throwable) {
                exit(1);
            }
        }

        $status = CheckpointProcessWait::status($pid);
        if (!pcntl_wifsignaled($status) || pcntl_wtermsig($status) !== SIGKILL) {
            throw new \RuntimeException('Proof child did not terminate at the intended SIGKILL boundary.');
        }
    }

    public static function terminate(): never
    {
        if (!posix_kill(posix_getpid(), SIGKILL)) {
            exit(1);
        }
        exit(1);
    }
}
