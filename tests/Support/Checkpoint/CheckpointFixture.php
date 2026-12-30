<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationIdentity;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\InvocationTarget;
use KaririCode\AI\Agent\Lifecycle\InvocationLifecycle;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;

/** Synthetic request only. No production identities or tool effects are present. */
final readonly class CheckpointFixture
{
    public SyntheticContext $context;
    public DateTimeImmutable $at;

    public function __construct(string $tenant = 'tenant-a', string $actor = 'actor-a')
    {
        $this->context = new SyntheticContext(new SyntheticIdentity($actor, $tenant));
        $this->at = new DateTimeImmutable('@90');
    }

    public function record(string $invocation = 'inv-1', string $key = 'key-1', string $digest = ''): InvocationCheckpoint
    {
        $id = InvocationIdentity::from(
            invocationId: $invocation,
            correlationId: 'correlation-' . $invocation,
            idempotencyKey: $key,
            attemptId: 'attempt-' . $invocation,
        );
        $target = InvocationTarget::fromDigest(
            action: 'read',
            resource: 'resource-1',
            tool: 'tool.read',
            argumentsDigest: $digest === '' ? str_repeat('a', 64) : $digest,
        );
        if ($id === null || $target === null) {
            throw new \LogicException('Invalid checkpoint proof fixture.');
        }

        $binding = AuthorizationBinding::capture(
            context: $this->context,
            target: $target,
            expiresAt: new DateTimeImmutable('@100'),
            at: $this->at,
        );
        if ($binding === null) {
            throw new \LogicException('Invalid synthetic binding fixture.');
        }

        return InvocationCheckpoint::proposed($id, $binding);
    }

    public function transition(InvocationCheckpoint $record, InvocationObservation $observation): InvocationCheckpoint
    {
        return $record->prepare(
            expectedRevision: $record->revision,
            observation: $observation,
            lifecycle: new InvocationLifecycle(),
            recheck: new InvocationRecheck(context: $this->context, target: $record->binding->target, now: fn(): DateTimeImmutable => $this->at),
        )->replacement ?? throw new \LogicException('Invalid transition in proof fixture.');
    }
}
