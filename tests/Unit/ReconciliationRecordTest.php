<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Persistence\PersistenceOutcome;
use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReconciliationRecordTest extends TestCase
{
    #[Test]
    public function acceptsOnlyEvidenceBackedTerminalResolutions(): void
    {
        $success = ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, 'provider receipt #42');
        $absence = ReconciliationRecord::resolve(InvocationObservation::ReconciledAbsence, 'provider log confirms absent');

        self::assertNotNull($success);
        self::assertSame(InvocationObservation::ReconciledSuccess, $success->observation);
        self::assertSame('provider receipt #42', $success->evidence);

        self::assertNotNull($absence);
        self::assertSame(InvocationObservation::ReconciledAbsence, $absence->observation);
        self::assertSame('provider log confirms absent', $absence->evidence);
    }

    #[Test]
    #[Group('fail-closed')]
    public function rejectsEmptyEvidenceAndNonResolutionObservations(): void
    {
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, ''));
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::ReconciledSuccess, '   '));
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::FailureCertain, 'unverified'));
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::OutcomeUncertain, 'timeout'));
        self::assertNull(ReconciliationRecord::resolve(InvocationObservation::ReconciliationEscalated, 'still unknown'));
    }

    #[Test]
    public function persistenceOutcomeDistinguishesNewWritesFromReplayAndConflict(): void
    {
        self::assertNotSame(PersistenceOutcome::Saved, PersistenceOutcome::Replayed);
        self::assertNotSame(PersistenceOutcome::Inserted, PersistenceOutcome::Conflict);
        self::assertNotSame(PersistenceOutcome::Denied, PersistenceOutcome::Unconfirmed);
    }
}
