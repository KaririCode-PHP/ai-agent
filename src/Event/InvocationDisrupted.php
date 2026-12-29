<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Event;

use KaririCode\AI\Agent\Enum\Disruption;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;

/**
 * Something failed around an invocation, and the library went on.
 *
 * It has the ids of the invocation, its tenant, the reason and the class of the
 * exception. It has no text of the exception, no arguments, no result and no
 * person, so it can go to a metric or to a log that many people read. The
 * exception itself is in the ExecutionResult of the caller.
 *
 * - $tenantId is null when the failure came before the tenant was known.
 * - $failureClass is null when nothing threw an exception, for example when
 *   another worker took the invocation over. A class without a name is there as
 *   PHP calls it, for example RuntimeException@anonymous.
 *
 * Preconditions: none. The library creates it.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none. A listener that throws an exception changes nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Enum\Disruption;
 * use KaririCode\AI\Agent\Event\InvocationDisrupted;
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 *
 * $lines = [];
 * $listener = static function (object $event) use (&$lines): void {   // the last argument of an InvocationExecutor
 *     if ($event instanceof InvocationDisrupted) {
 *         $lines[] = "{$event->reason->name} {$event->tenantId}/{$event->identity->invocationId} {$event->failureClass}";
 *     }
 * };
 *
 * $identity = InvocationIdentity::from(
 *     invocationId: 'inv-1',
 *     correlationId: 'question-7',
 *     idempotencyKey: 'invoice-42-42-42-42',
 *     attemptId: 'attempt-1',
 * );
 * $listener(new InvocationDisrupted($identity, 'acme', Disruption::EffectFailed, RuntimeException::class));
 * assert($lines === ['EffectFailed acme/inv-1 RuntimeException']);
 * ```
 *
 * References: KC-AI-011-R06; Specification §8.3.
 *
 * @experimental
 */
final readonly class InvocationDisrupted
{
    public function __construct(
        public InvocationIdentity $identity,
        public ?string $tenantId,
        public Disruption $reason,
        public ?string $failureClass = null,
    ) {}
}
