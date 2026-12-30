<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

/** A bounded wait for a child belonging to the disposable proof. */
final class CheckpointProcessWait
{
    public static function status(int $pid): int
    {
        $deadline = hrtime(true) + 30_000_000_000;
        do {
            $status = 0;
            $result = pcntl_waitpid($pid, $status, WNOHANG);
            if ($result === $pid && \is_int($status)) {
                return $status;
            }
            if ($result === -1) {
                throw new \RuntimeException('Cannot observe the checkpoint proof worker.');
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);

        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        throw new \RuntimeException('Checkpoint proof worker exceeded its deadline.');
    }
}
