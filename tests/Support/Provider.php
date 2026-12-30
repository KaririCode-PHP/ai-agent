<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;

/** A payment provider that every process of a test sees: a file with a line for each payment and for each question. */
final readonly class Provider implements ReconciliationAuthority
{
    private string $file;

    public function __construct()
    {
        $file = tempnam(sys_get_temp_dir(), 'kc-ai-agent-provider-');
        $this->file = $file === false ? throw new \RuntimeException('Could not create the file of the provider.') : $file;
    }

    /** Pays, and returns the id of the receipt. */
    public function pay(string $attempt): string
    {
        $this->write("paid {$attempt}");

        return "receipt-{$attempt}";
    }

    #[\Override]
    public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord
    {
        $this->write("asked {$identity->attemptId}");

        return \in_array($identity->attemptId, $this->payments(), true)
            ? ReconciliationRecord::happened("receipt-{$identity->attemptId}")
            : ReconciliationRecord::didNotHappen("search-{$identity->attemptId}");
    }

    /** @return list<string> the attempts that paid */
    public function payments(): array
    {
        return $this->read('paid');
    }

    /** @return list<string> the attempts that somebody asked about */
    public function questions(): array
    {
        return $this->read('asked');
    }

    public function close(): void
    {
        unlink($this->file);
    }

    private function write(string $line): void
    {
        file_put_contents($this->file, "{$line}\n", \FILE_APPEND | \LOCK_EX);
    }

    /** @return list<string> */
    private function read(string $what): array
    {
        preg_match_all("/^{$what} (.+)$/m", (string) file_get_contents($this->file), $lines);

        return $lines[1];
    }
}
