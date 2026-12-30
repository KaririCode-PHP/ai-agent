<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationLifecycleTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('combinations')]
    public function acceptsOnlyTheDocumentedTransition(
        InvocationState $source,
        InvocationObservation $observation,
        ?InvocationState $destination,
    ): void {
        $policy = new InvocationLifecycle();

        self::assertSame($destination, $policy->next($source, $observation));
    }

    /**
     * Independent positive list from INVOCATION_LIFECYCLE.md; every other pair
     * must be refused, rather than allowing unknown outcomes to be retried.
     *
     * @return iterable<string, array{InvocationState, InvocationObservation, ?InvocationState}>
     */
    public static function combinations(): iterable
    {
        $allowed = [
            'proposed:AuthorizationVerified' => 'authorized',
            'proposed:AuthorizationOrApprovalDenied' => 'denied',
            'proposed:DispatchProvenAbsent' => 'cancelled_local',
            'authorized:AuthorizationOrApprovalDenied' => 'denied',
            'authorized:DispatchProvenAbsent' => 'cancelled_local',
            'authorized:DispatchIntentCommitted' => 'running',
            'running:CompletionVerified' => 'succeeded',
            'running:FailureCertain' => 'failed',
            'running:DispatchProvenAbsent' => 'cancelled_local',
            'running:RemoteCancellationConfirmed' => 'cancelled_remote',
            'running:OutcomeUncertain' => 'unknown',
            'unknown:ReconciledSuccess' => 'succeeded',
            'unknown:ReconciledAbsence' => 'failed',
            'unknown:ReconciliationEscalated' => 'unknown',
        ];

        foreach (InvocationState::cases() as $source) {
            foreach (InvocationObservation::cases() as $observation) {
                $key = $source->value . ':' . $observation->name;
                $destination = $allowed[$key] ?? null;
                yield $key => [$source, $observation, $destination === null ? null : InvocationState::from($destination)];
            }
        }
    }

    #[Test]
    #[DataProvider('terminalStates')]
    public function identifiesAbsorbingStates(InvocationState $state, bool $terminal): void
    {
        self::assertSame($terminal, $state->isTerminal());
    }

    /** @return iterable<string, array{InvocationState, bool}> */
    public static function terminalStates(): iterable
    {
        $terminals = ['succeeded', 'failed', 'denied', 'cancelled_local', 'cancelled_remote'];

        foreach (InvocationState::cases() as $state) {
            yield $state->value => [$state, \in_array($state->value, $terminals, true)];
        }
    }
}
