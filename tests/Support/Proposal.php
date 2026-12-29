<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\InvocationCheckpoint;
use KaririCode\AI\Agent\Invocation\InvocationIdentity;
use KaririCode\AI\Agent\Invocation\InvocationRecheck;
use KaririCode\AI\Agent\Invocation\InvocationTarget;

/** What the tests propose: ana of acme pays invoice 42. Nobody is a real person, and nothing is paid. */
final readonly class Proposal
{
    public function __construct(
        public string $invocation = 'inv-1',
        public string $key = 'pay-invoice-42-0001',
        public string $attempt = 'attempt-1',
        public string $person = 'ana',
        public string $tenant = 'acme',
        public string $arguments = '{"invoice":"42"}',
        public int $expiresAt = 1_000,
    ) {}

    /** The invocation as it is before anybody stored it. */
    public function checkpoint(): InvocationCheckpoint
    {
        $identity = InvocationIdentity::from(
            invocationId: $this->invocation,
            correlationId: 'question-7',
            idempotencyKey: $this->key,
            attemptId: $this->attempt,
        );
        $binding = AuthorizationBinding::capture(
            context: $this->context(),
            target: $this->target(),
            expiresAt: new DateTimeImmutable('@' . $this->expiresAt),
            at: new DateTimeImmutable('@0'),
        );
        if ($identity === null || $binding === null) {
            throw new \LogicException('The proposal of the test is not a valid one.');
        }

        return InvocationCheckpoint::proposed($identity, $binding);
    }

    public function context(): SyntheticContext
    {
        return new SyntheticContext(new SyntheticIdentity($this->person, $this->tenant));
    }

    /** @param Closure(): DateTimeImmutable $now */
    public function recheck(Closure $now): InvocationRecheck
    {
        return new InvocationRecheck(context: $this->context(), target: $this->target(), now: $now);
    }

    private function target(): InvocationTarget
    {
        return InvocationTarget::fromDigest(
            action: 'invoice.pay',
            resource: 'invoice/42',
            tool: 'billing.pay_invoice',
            argumentsDigest: hash('sha256', $this->arguments),
        ) ?? throw new \LogicException('The target of the test is not a valid one.');
    }
}
