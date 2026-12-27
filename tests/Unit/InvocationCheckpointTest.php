<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTime;
use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\CheckpointOutcome;
use KaririCode\AI\Agent\Invocation\CheckpointProposal;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationIdentity;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\InvocationRevision;
use KaririCode\AI\Agent\Invocation\InvocationTarget;
use KaririCode\AI\Agent\Invocation\ReplayDisposition;
use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Lifecycle\InvocationState;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationCheckpointTest extends TestCase
{
    #[Test]
    public function immutableProposalPreservesEveryStableIdentifier(): void
    {
        $checkpoint = $this->checkpoint();
        $result = $checkpoint->prepare(
            expectedRevision: InvocationRevision::initial(),
            observation: InvocationObservation::AuthorizationVerified,
            lifecycle: new InvocationLifecycle(),
            recheck: $this->recheck(),
        );

        self::assertSame(CheckpointOutcome::Prepared, $result->outcome);
        self::assertSame(0, $result->observedRevision->value);
        $next = $result->replacement;
        self::assertNotNull($next);
        self::assertSame(1, $next->revision->value);
        self::assertSame(InvocationState::Authorized, $next->state);
        self::assertSame('inv_1', $next->identity->invocationId);
        self::assertSame('corr_1', $next->identity->correlationId);
        self::assertSame('key_1', $next->identity->idempotencyKey);
        self::assertSame('attempt_1', $next->identity->attemptId);
        self::assertSame($checkpoint->binding, $next->binding);
        self::assertSame(InvocationState::Proposed, $checkpoint->state);
        self::assertSame(0, $checkpoint->revision->value);
    }

    #[Test]
    #[Group('fail-closed')]
    public function staleRevisionAndUnestablishedLifecycleCannotProposeAChange(): void
    {
        $checkpoint = $this->checkpoint();
        $first = $checkpoint->prepare(
            expectedRevision: InvocationRevision::initial(),
            observation: InvocationObservation::AuthorizationVerified,
            lifecycle: new InvocationLifecycle(),
            recheck: $this->recheck(),
        )->replacement;
        self::assertNotNull($first);

        $conflict = $first->prepare(
            expectedRevision: InvocationRevision::initial(),
            observation: InvocationObservation::DispatchIntentCommitted,
            lifecycle: new InvocationLifecycle(),
        );
        self::assertSame(CheckpointOutcome::RevisionConflict, $conflict->outcome);
        self::assertSame(1, $conflict->observedRevision->value);
        self::assertNull($conflict->replacement);

        $refused = $first->prepare(
            expectedRevision: $first->revision,
            observation: InvocationObservation::CompletionVerified,
            lifecycle: new InvocationLifecycle(),
        );
        self::assertSame(CheckpointOutcome::TransitionRefused, $refused->outcome);
        self::assertSame(1, $refused->observedRevision->value);
        self::assertNull($refused->replacement);
        self::assertSame(InvocationState::Authorized, $first->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function authorizationAndDispatchIntentRequireAMatchingCurrentBinding(): void
    {
        $checkpoint = $this->checkpoint();
        $lifecycle = new InvocationLifecycle();
        $missing = $checkpoint->prepare(expectedRevision: $checkpoint->revision, observation: InvocationObservation::AuthorizationVerified, lifecycle: $lifecycle);
        self::assertSame(CheckpointOutcome::TransitionRefused, $missing->outcome);
        $valid = $checkpoint->prepare(expectedRevision: $checkpoint->revision, observation: InvocationObservation::AuthorizationVerified, lifecycle: $lifecycle, recheck: $this->recheck());
        $authorized = $valid->replacement;
        self::assertNotNull($authorized);

        foreach ([$this->recheck(tenant: 'other'), $this->recheck(digest: str_repeat('b', 64)), $this->recheck(instant: 100)] as $recheck) {
            $denied = $authorized->prepare(expectedRevision: $authorized->revision, observation: InvocationObservation::DispatchIntentCommitted, lifecycle: $lifecycle, recheck: $recheck);
            self::assertSame(CheckpointOutcome::TransitionRefused, $denied->outcome);
            self::assertNull($denied->replacement);
        }

        $missing = $authorized->prepare(expectedRevision: $authorized->revision, observation: InvocationObservation::DispatchIntentCommitted, lifecycle: $lifecycle);
        self::assertSame(CheckpointOutcome::TransitionRefused, $missing->outcome);
        $prepared = $authorized->prepare(expectedRevision: $authorized->revision, observation: InvocationObservation::DispatchIntentCommitted, lifecycle: $lifecycle, recheck: $this->recheck());
        self::assertSame(CheckpointOutcome::Prepared, $prepared->outcome);
        self::assertSame(InvocationState::Running, $prepared->replacement?->state);
    }

    #[Test]
    public function simultaneousCandidatesAreNotAClaimOfDurableCas(): void
    {
        $checkpoint = $this->checkpoint();
        $policy = new InvocationLifecycle();
        $a = $checkpoint->prepare(expectedRevision: $checkpoint->revision, observation: InvocationObservation::AuthorizationVerified, lifecycle: $policy, recheck: $this->recheck());
        $b = $checkpoint->prepare(expectedRevision: $checkpoint->revision, observation: InvocationObservation::AuthorizationOrApprovalDenied, lifecycle: $policy);
        self::assertSame(CheckpointOutcome::Prepared, $a->outcome);
        self::assertSame(CheckpointOutcome::Prepared, $b->outcome);
        self::assertSame(0, $a->observedRevision->value);
        self::assertSame(0, $b->observedRevision->value);
        self::assertSame(InvocationState::Authorized, $a->replacement?->state);
        self::assertSame(InvocationState::Denied, $b->replacement?->state);
        self::assertSame(InvocationState::Proposed, $checkpoint->state);
    }

    #[Test]
    #[Group('fail-closed')]
    public function replayComparisonDistinguishesTenantAndSemanticConflict(): void
    {
        $checkpoint = $this->checkpoint();
        self::assertSame(ReplayDisposition::IdenticalRequest, $checkpoint->compareReplay('key_1', $this->binding()));
        self::assertSame(ReplayDisposition::DifferentKey, $checkpoint->compareReplay('key_2', $this->binding()));
        self::assertSame(ReplayDisposition::DifferentKey, $checkpoint->compareReplay('key_1', $this->binding(tenant: 'other')));
        self::assertSame(ReplayDisposition::ConflictingRequest, $checkpoint->compareReplay('key_1', $this->binding(actor: 'other')));
        self::assertSame(ReplayDisposition::ConflictingRequest, $checkpoint->compareReplay('key_1', $this->binding(digest: str_repeat('b', 64))));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalidIdentifiers')]
    public function invalidCheckpointIdentityIsRefused(string $id, string $correlation, string $key, string $attempt): void
    {
        self::assertNull(InvocationIdentity::from(
            invocationId: $id,
            correlationId: $correlation,
            idempotencyKey: $key,
            attemptId: $attempt,
        ));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'missing invocation' => ['', 'corr', 'key', 'attempt'];
        yield 'missing correlation' => ['id', '', 'key', 'attempt'];
        yield 'missing key' => ['id', 'corr', '', 'attempt'];
        yield 'missing attempt' => ['id', 'corr', 'key', ''];
        yield 'oversized invocation' => [str_repeat('a', 129), 'corr', 'key', 'attempt'];
        yield 'oversized correlation' => ['id', str_repeat('a', 129), 'key', 'attempt'];
        yield 'oversized key' => ['id', 'corr', str_repeat('a', 256), 'attempt'];
        yield 'oversized attempt' => ['id', 'corr', 'key', str_repeat('a', 129)];
    }

    #[Test]
    public function acceptsExactIdentityCharacterLimits(): void
    {
        $identity = InvocationIdentity::from(
            invocationId: str_repeat('😀', 128),
            correlationId: str_repeat('é', 128),
            idempotencyKey: str_repeat('a', 255),
            attemptId: str_repeat('a', 128),
        );
        self::assertNotNull($identity);
        self::assertSame(str_repeat('😀', 128), $identity->invocationId);
        self::assertSame(str_repeat('é', 128), $identity->correlationId);
        self::assertSame(str_repeat('a', 255), $identity->idempotencyKey);
        self::assertSame(str_repeat('a', 128), $identity->attemptId);
    }

    #[Test]
    public function revisionDoesNotWrapOrCoerce(): void
    {
        self::assertNull(InvocationRevision::from(-1));
        $zero = InvocationRevision::from(0);
        self::assertNotNull($zero);
        self::assertSame(0, $zero->value);
        $penultimate = InvocationRevision::from(PHP_INT_MAX - 1);
        self::assertNotNull($penultimate);
        $last = $penultimate->next();
        self::assertNotNull($last);
        self::assertSame(PHP_INT_MAX, $last->value);
        self::assertNull($last->next());
        $result = CheckpointProposal::exhausted($last);
        self::assertSame(CheckpointOutcome::RevisionExhausted, $result->outcome);
        self::assertSame($last, $result->observedRevision);
        self::assertNull($result->replacement);
    }

    #[Test]
    public function reusedRecheckReadsTheClockAgainBeforeDispatch(): void
    {
        $checkpoint = $this->checkpoint();
        $lifecycle = new InvocationLifecycle();
        $context = $this->createMock(ContextStorage::class);
        $context->method('find')->with(Identity::class)->willReturn(new SyntheticIdentity('alice', 'tenant_a'));
        $clock = new DateTime('@99');
        $recheck = new InvocationRecheck(
            context: $context,
            target: $checkpoint->binding->target,
            now: static fn(): DateTimeImmutable => DateTimeImmutable::createFromMutable($clock),
        );
        $authorized = $checkpoint->prepare(
            expectedRevision: $checkpoint->revision,
            observation: InvocationObservation::AuthorizationVerified,
            lifecycle: $lifecycle,
            recheck: $recheck,
        )->replacement;
        self::assertNotNull($authorized);
        $clock->setTimestamp(100);
        $denied = $authorized->prepare(
            expectedRevision: $authorized->revision,
            observation: InvocationObservation::DispatchIntentCommitted,
            lifecycle: $lifecycle,
            recheck: $recheck,
        );
        self::assertSame(CheckpointOutcome::TransitionRefused, $denied->outcome);
        self::assertNull($denied->replacement);
    }

    private function checkpoint(): InvocationCheckpoint
    {
        $identity = InvocationIdentity::from(
            invocationId: 'inv_1',
            correlationId: 'corr_1',
            idempotencyKey: 'key_1',
            attemptId: 'attempt_1',
        );
        self::assertNotNull($identity);

        return InvocationCheckpoint::proposed($identity, $this->binding());
    }

    private function recheck(string $tenant = 'tenant_a', string $digest = '', int $instant = 90): InvocationRecheck
    {
        $context = $this->createMock(ContextStorage::class);
        $context->expects(self::any())->method('find')->with(Identity::class)->willReturn(new SyntheticIdentity('alice', $tenant));
        $target = InvocationTarget::fromDigest(
            action: 'read',
            resource: 'invoice/1',
            tool: 'invoice.read',
            argumentsDigest: $digest === '' ? str_repeat('a', 64) : $digest,
        );
        self::assertNotNull($target);

        return new InvocationRecheck(context: $context, target: $target, now: static fn(): DateTimeImmutable => new DateTimeImmutable('@' . $instant));
    }

    private function binding(string $actor = 'alice', string $tenant = 'tenant_a', string $digest = ''): AuthorizationBinding
    {
        $context = $this->createMock(ContextStorage::class);
        $context->expects(self::any())->method('find')->with(Identity::class)->willReturn(new SyntheticIdentity($actor, $tenant));
        $target = InvocationTarget::fromDigest(
            action: 'read',
            resource: 'invoice/1',
            tool: 'invoice.read',
            argumentsDigest: $digest === '' ? str_repeat('a', 64) : $digest,
        );
        self::assertNotNull($target);
        $binding = AuthorizationBinding::capture(
            context: $context,
            target: $target,
            expiresAt: new DateTimeImmutable('@100'),
            at: new DateTimeImmutable('@90'),
        );
        self::assertNotNull($binding);

        return $binding;
    }
}
