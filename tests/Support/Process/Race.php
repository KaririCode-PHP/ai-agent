<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Process;

use Closure;

/** Processes that come to the same point and then go on at the same moment. */
final class Race
{
    private const int SECONDS = 30;

    /**
     * @param Closure(int): (Closure(): string) $runner prepares the process with that number, from 0, and returns what it does after the start
     *
     * @return list<string> the results in the order of the numbers; '' for a process that failed or died
     */
    public static function run(int $processes, Closure $runner): array
    {
        $directory = sys_get_temp_dir() . '/kc-ai-agent-race-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create the directory of the race.');
        }

        $children = [];
        for ($index = 0; $index < $processes; ++$index) {
            $children[] = Child::run(static function () use ($directory, $index, $runner): void {
                try {
                    $go = $runner($index);
                } finally {
                    file_put_contents("{$directory}/ready-{$index}", '');   // also when it failed: nobody waits for it then
                }
                self::until(static fn(): bool => file_exists("{$directory}/go"));
                file_put_contents("{$directory}/result-{$index}", $go());
            });
        }
        self::until(static fn(): bool => \count(self::files("{$directory}/ready-*")) === $processes);
        file_put_contents("{$directory}/go", '');

        $results = [];
        foreach ($children as $index => $child) {
            $child->wait();
            $results[] = is_file("{$directory}/result-{$index}") ? (string) file_get_contents("{$directory}/result-{$index}") : '';
        }
        array_map(unlink(...), self::files("{$directory}/*"));
        rmdir($directory);

        return $results;
    }

    /** @param Closure(): bool $condition */
    private static function until(Closure $condition): void
    {
        $deadline = hrtime(true) + self::SECONDS * 1_000_000_000;
        while (!$condition()) {
            if (hrtime(true) >= $deadline) {
                throw new \RuntimeException('The processes of the race did not come together in time.');
            }
            usleep(200);
            clearstatcache();
        }
    }

    /** @return list<string> */
    private static function files(string $pattern): array
    {
        $files = glob($pattern);

        return $files === false ? [] : $files;
    }
}
