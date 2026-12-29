<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Process;

use Closure;

/** One process of its own, forked from the test, which waits for it for a limited time. */
final readonly class Child
{
    private const int SECONDS = 30;

    private function __construct(public int $pid) {}

    /**
     * A child ends by SIGKILL, also when its work is done: no destructor and no
     * shutdown function of the parent runs in it.
     *
     * @param Closure(): mixed $work
     */
    public static function run(Closure $work): self
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Could not start a process for the test.');
        }
        if ($pid === 0) {
            try {
                $work();
            } catch (\Throwable $failure) {
                fwrite(STDERR, $failure::class . ': ' . $failure->getMessage() . "\n" . $failure->getTraceAsString() . "\n");
            }
            self::die();
        }

        return new self($pid);
    }

    /** What a crash of the machine does to the process that calls this. */
    public static function die(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    public function wait(): void
    {
        $deadline = hrtime(true) + self::SECONDS * 1_000_000_000;
        while (pcntl_waitpid($this->pid, $status, WNOHANG) === 0) {
            if (hrtime(true) >= $deadline) {
                posix_kill($this->pid, SIGKILL);
                pcntl_waitpid($this->pid, $status);

                throw new \RuntimeException('A process of the test did not end in time.');
            }
            usleep(500);
        }
    }
}
