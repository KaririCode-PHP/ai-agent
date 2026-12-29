<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Core\InvocationRecheck;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;

/** What the tests propose: ana of acme pays invoice 42. Nobody is a real person, and nothing is paid. */
final readonly class Proposal
{
    /** @param array<string, mixed> $arguments */
    public function __construct(
        public string $invocation = 'inv-1',
        public string $key = 'invoice-42-42-42-42',
        public string $attempt = 'attempt-1',
        public string $person = 'ana',
        public string $tenant = 'acme',
        public array $arguments = ['invoice' => '42'],
        public int $expiresAt = 1_000,
    ) {}

    /** The invocation as it is before anybody stored it. */
    public function checkpoint(): InvocationCheckpoint
    {
        $proposal = $this->proposal();
        $binding = AuthorizationBinding::of(new SyntheticIdentity($this->person, $this->tenant), $proposal);

        return InvocationCheckpoint::proposed($proposal->identity, $binding ?? throw new \LogicException('The person of the test is not a valid one.'));
    }

    public function proposal(): InvocationProposal
    {
        $identity = InvocationIdentity::from(
            invocationId: $this->invocation,
            correlationId: 'question-7',
            idempotencyKey: $this->key,
            attemptId: $this->attempt,
        );
        $target = InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice');
        $proposal = $identity === null || $target === null ? null : InvocationProposal::from(
            identity: $identity,
            target: $target,
            arguments: $this->arguments,
            expiresAt: new DateTimeImmutable('@' . $this->expiresAt),
        );

        return $proposal ?? throw new \LogicException('The proposal of the test is not a valid one.');
    }

    public function context(): SyntheticContext
    {
        return new SyntheticContext(new SyntheticIdentity($this->person, $this->tenant));
    }

    /** @param Closure(): DateTimeImmutable $now */
    public function recheck(Closure $now): InvocationRecheck
    {
        return new InvocationRecheck(context: $this->context(), proposal: $this->proposal(), now: $now);
    }
}
