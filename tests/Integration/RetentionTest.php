<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Integration;

use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use PHPUnit\Framework\Attributes\Test;

/** Runs the statements that ADR-002 shows under "How long, and how to delete", as an application copies them. */
final class RetentionTest extends StoreTestCase
{
    private const string DECISION = __DIR__ . '/../../docs/adr/ADR-002-one-attempt-per-invocation.md';

    #[Test]
    public function oneTenantCanBeDeletedAlone(): void
    {
        foreach (['acme', 'ACME', 'globex'] as $tenant) {
            $this->endWithEvidence(new Proposal(tenant: $tenant));
        }

        $this->delete(0, hash('sha256', 'acme'));

        self::assertNull($this->worker()->load('acme', 'inv-1'));
        self::assertNotNull($this->worker()->load('ACME', 'inv-1'));
        self::assertNotNull($this->worker()->load('globex', 'inv-1'));
        self::assertEquals(2, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence')->fetchOne());
    }

    #[Test]
    public function onlyWhatEndedLongAgoIsOld(): void
    {
        $this->endWithEvidence(new Proposal(invocation: 'old', key: 'pay-invoice-41-0001', attempt: 'old'));
        $this->bring($this->worker(), InvocationState::Running, new Proposal(invocation: 'running', key: 'pay-invoice-42-0001', attempt: 'running'));
        $this->bring($this->worker(), InvocationState::Unknown, new Proposal(invocation: 'unknown', key: 'pay-invoice-43-0001', attempt: 'unknown'));
        $this->now = 200;
        $this->endWithEvidence(new Proposal(invocation: 'new', key: 'pay-invoice-44-0001', attempt: 'new'));

        $this->delete(1, 200 * 1_000_000);

        self::assertNull($this->worker()->load('acme', 'old'));
        foreach (['running', 'unknown', 'new'] as $kept) {
            self::assertNotNull($this->worker()->load('acme', $kept), $kept);
        }
        self::assertEquals(1, $this->db->open()->executeQuery('SELECT COUNT(*) FROM kc_ai_agent_evidence')->fetchOne());
    }

    private function endWithEvidence(Proposal $proposal): void
    {
        $evidence = ReconciliationRecord::happened("receipt-{$proposal->invocation}");
        self::assertNotNull($evidence);
        $this->worker()->reconcile($this->bring($this->worker(), InvocationState::Unknown, $proposal), $evidence);
    }

    /** Runs both statements of one example, each with its only parameter. */
    private function delete(int $example, int|string $parameter): void
    {
        self::assertSame(2, preg_match_all('/^```sql\n(.+?)^```$/ms', (string) file_get_contents(self::DECISION), $examples));
        $connection = $this->db->open();
        $statements = array_filter(array_map(trim(...), explode(';', $examples[1][$example] ?? '')), static fn(string $sql): bool => $sql !== '');
        self::assertCount(2, $statements);
        foreach ($statements as $statement) {
            $connection->executeStatement($statement, [$parameter]);
        }
    }
}
