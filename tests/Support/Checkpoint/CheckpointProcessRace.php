<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use Closure;

/** Independent processes synchronized with files, all with bounded waits. */
final class CheckpointProcessRace
{
    /**
     * @param Closure(int): ProofOutcome $work
     * @return list<string>
     */
    public function run(int $workers, Closure $work): array
    {
        $directory = sys_get_temp_dir() . '/kc-agent-race-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create the proof barrier.');
        }

        $pids = [];
        try {
            for ($index = 0; $index < $workers; ++$index) {
                $pids[] = $this->fork(directory: $directory, index: $index, work: $work);
            }

            $this->waitForReady($directory, $workers);
            self::write($directory . '/go', 'go');

            return $this->collect($directory, $pids);
        } finally {
            $this->terminateRemaining($pids);
            $files = glob($directory . '/*');
            foreach ($files === false ? [] : $files as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @param Closure(int): ProofOutcome $work */
    private function fork(string $directory, int $index, Closure $work): int
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Could not start a proof worker.');
        }
        if ($pid !== 0) {
            return $pid;
        }

        try {
            self::write($directory . '/ready-' . $index, 'ready');
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($directory . '/go')) {
                if (hrtime(true) >= $deadline) {
                    exit(1);
                }
                usleep(1000);
                clearstatcache(true, $directory . '/go');
            }

            self::write($directory . '/result-' . $index, $work($index)->name);
            exit(0);
        } catch (\Throwable) {
            exit(1);
        }
    }

    private function waitForReady(string $directory, int $workers): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        while ($this->readyCount($directory) !== $workers) {
            if (hrtime(true) >= $deadline) {
                throw new \RuntimeException('Proof workers did not reach the barrier.');
            }
            usleep(1000);
        }
    }

    /**
     * @param list<int> $pids
     * @return list<string>
     */
    private function collect(string $directory, array $pids): array
    {
        $results = [];
        foreach ($pids as $index => $pid) {
            $status = CheckpointProcessWait::status($pid);
            if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                throw new \RuntimeException('Checkpoint proof worker failed.');
            }
            $result = file_get_contents($directory . '/result-' . $index);
            if ($result === false) {
                throw new \RuntimeException('Checkpoint proof worker result missing.');
            }
            $results[] = $result;
        }

        return $results;
    }

    private function readyCount(string $directory): int
    {
        $files = glob($directory . '/ready-*');

        return $files === false ? 0 : \count($files);
    }

    /** @param list<int> $pids */
    private function terminateRemaining(array $pids): void
    {
        foreach ($pids as $pid) {
            $status = 0;
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    private static function write(string $path, string $value): void
    {
        if (file_put_contents($path, $value) === false) {
            throw new \RuntimeException('Checkpoint proof barrier write failed.');
        }
    }
}
