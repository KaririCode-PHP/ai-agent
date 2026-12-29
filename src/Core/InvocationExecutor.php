<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Core;

use Closure;
use DateTimeImmutable;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\Contract\CheckpointStore;
use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
use KaririCode\AI\Agent\Enum\Disruption;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Enum\PersistenceOutcome;
use KaririCode\AI\Agent\Event\InvocationDisrupted;
use KaririCode\AI\Agent\Exception\CorruptRecordException;
use KaririCode\AI\Agent\Exception\OpenTransactionException;
use KaririCode\AI\Agent\ValueObject\Dispatch;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use KaririCode\AI\Agent\ValueObject\ExecutionResult;
use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\Contract\Context\ContextStorage;

/**
 * Runs an effect that a model proposed, at most once, and records how it ended.
 *
 * execute() stores the request, asks the policy, claims the dispatch, asks the
 * policy again, runs the effect with the arguments that were approved, and
 * stores the end. The same request under the same key never runs the effect
 * again: its caller gets the state. Something that prevents the effect is an
 * answer and not an exception.
 *
 * recover() finds what a dead process left. A scheduler calls it, for example
 * once a minute. It ends what no worker had claimed, asks for evidence about the
 * rest, and never runs an effect.
 *
 * The effect is a closure that calls the provider. It gets the arguments of the
 * proposal and a deadline. Give the provider a timeout that ends before the
 * deadline, and the idempotency key if it accepts one. The library cannot stop
 * an effect that takes longer.
 *
 * Preconditions: the application has authenticated the person and has stored
 * the identity in the context. The application chooses the idempotency key, one
 * for each thing that may happen once, such as the payment of invoice 42; not a
 * model, and not a new one for each click.
 *
 * A listener of the application gets an InvocationDisrupted for each failure
 * that the library catches. Without one, a failure of recovery is not seen.
 *
 * Thread-safety: as safe as its store, its policy, its authority and its clock.
 * One store is one worker, so each process builds its own.
 *
 * Side effects: writes to the store, calls the listener, and execute() runs the
 * effect. No transaction is open while the policy decides, while the effect
 * runs and while the authority asks the provider.
 *
 * Example:
 *
 * ```php
 * use Composer\InstalledVersions;
 * use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
 * use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
 * use KaririCode\AI\Agent\Core\InvocationExecutor;
 * use KaririCode\AI\Agent\Enum\ExecutionReason;
 * use KaririCode\AI\Agent\Enum\InvocationState;
 * use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
 * use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
 * use KaririCode\AI\Agent\ValueObject\EffectOutcome;
 * use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
 * use KaririCode\AI\Agent\ValueObject\InvocationLimits;
 * use KaririCode\AI\Agent\ValueObject\InvocationProposal;
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
 * use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
 * use KaririCode\Contract\Context\ContextStorage;
 * use KaririCode\Contract\Security\Identity;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $ana = new class implements Identity {
 *     public string $subject = 'ana';
 *     public array $roles = ['accountant'], $scopes = [], $claims = ['tenant_id' => 'acme'];
 *     public function hasRole(string $role): bool { return in_array($role, $this->roles, true); }
 *     public function hasScope(string $scope): bool { return false; }
 *     public function hasAnyRole(string ...$roles): bool { return false; }
 *     public function hasAllScopes(string ...$scopes): bool { return false; }
 *     public function claim(string $key, mixed $default = null): mixed
 *     {
 *         return $this->claims[$key] ?? $default;
 *     }
 *     public function isAnonymous(): bool { return false; }
 * };
 * $context = new class implements ContextStorage {       // the runtime of the application has one
 *     private array $values = [];
 *     public function store(string $type, object $value): void { $this->values[$type] = $value; }
 *     public function find(string $type): ?object { return $this->values[$type] ?? null; }
 *     public function clear(): void { $this->values = []; }
 * };
 * $context->store(Identity::class, $ana);
 * $accountants = new class implements AuthorizationPolicy {
 *     public function allows(Identity $person, InvocationProposal $proposal): bool
 *     {
 *         return $person->hasRole('accountant') && $proposal->target->action === 'invoice.pay';
 *     }
 * };
 * $provider = new class implements ReconciliationAuthority {
 *     public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord
 *     {
 *         return null;                                   // asks the provider for the payment of this attempt
 *     }
 * };
 *
 * $db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $tables = InstalledVersions::getInstallPath('kariricode/ai-agent') . '/resources/database/agent.sql';
 * $db->executeStatement((string) file_get_contents($tables));
 * $now = static fn () => new DateTimeImmutable();
 * $executor = new InvocationExecutor(
 *     store: new DatabaseCheckpoints($db, new InvocationLimits(), $now),
 *     policy: $accountants,
 *     authority: $provider,
 *     now: $now,
 * );
 *
 * $proposal = InvocationProposal::from(
 *     identity: InvocationIdentity::from(
 *         invocationId: 'inv-1',
 *         correlationId: 'question-7',
 *         idempotencyKey: 'invoice-42-42-42-42',
 *         attemptId: 'attempt-1',
 *     ),
 *     target: InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice'),
 *     arguments: ['invoice' => '42'],
 *     expiresAt: new DateTimeImmutable('+5 minutes'),
 * );
 * $pay = static fn (array $arguments, DateTimeImmutable $deadline): EffectOutcome
 *     => EffectOutcome::succeeded("Invoice {$arguments['invoice']} is paid.", 'receipt-981');
 *
 * $first = $executor->execute($context, $proposal, $pay);
 * assert($first->reason === ExecutionReason::EffectRan && $first->state === InvocationState::Succeeded);
 * assert($first->result === 'Invoice 42 is paid.' && $first->stored);
 *
 * // the person pressed the button twice
 * $second = $executor->execute($context, $proposal, $pay);
 * assert($second->reason === ExecutionReason::Repeated && $second->state === InvocationState::Succeeded);
 * assert($second->result === null && $second->reference === 'receipt-981');
 *
 * // in the scheduler, and here no process died
 * assert($executor->recover(100) === 0);
 * ```
 *
 * References: KC-AI-011-R01, R02, R05, R06, R07; ADR-002; INVOCATION_LIFECYCLE.md.
 *
 * @experimental
 */
final readonly class InvocationExecutor
{
    /**
     * @param Closure(): DateTimeImmutable $now
     * @param null|Closure(object): void $listener gets an InvocationDisrupted for each failure, for example through an event dispatcher
     */
    public function __construct(
        private CheckpointStore $store,
        private AuthorizationPolicy $policy,
        private ReconciliationAuthority $authority,
        private Closure $now,
        private ?Closure $listener = null,
    ) {}

    /**
     * Runs the effect, unless something prevents it.
     *
     * @param Closure(array<string, mixed>, DateTimeImmutable): EffectOutcome $effect gets the arguments of the proposal and its deadline
     *
     * @phpstan-impure
     *
     * @throws CorruptRecordException   the record that holds the key is damaged, and nothing ran
     * @throws OpenTransactionException the connection of the store has an open transaction, and nothing ran
     */
    public function execute(ContextStorage $context, InvocationProposal $proposal, Closure $effect): ExecutionResult
    {
        $gate = $registered = $failure = null;
        try {
            $gate = PreDispatchGate::open(context: $context, proposal: $proposal, policy: $this->policy, now: $this->now);
            if ($gate === null) {
                return new ExecutionResult(ExecutionReason::Unauthenticated);
            }

            $proposed = InvocationCheckpoint::proposed($proposal->identity, $gate->approved);
            $earlier = $this->register($proposed);
            if ($earlier !== null) {
                return $earlier;
            }

            $registered = $proposed;
            $next = $this->dispatch($gate, $registered);
        } catch (CorruptRecordException|OpenTransactionException $mistake) {
            throw $mistake;
        } catch (\Throwable $failure) {
            $next = ExecutionReason::Unavailable;
            $this->report(reason: Disruption::CheckFailed, identity: $proposal->identity, tenantId: $gate?->approved->tenantId, failure: $failure);
        }

        if ($next instanceof Dispatch) {
            return $this->run(dispatch: $next, arguments: $proposal->arguments, effect: $effect);
        }

        return $registered === null
            // An earlier request can hold the key, and it may have ended well. So this answer has no state.
            ? new ExecutionResult(reason: $next, failure: $failure)
            : $this->refuse(proposed: $registered, reason: $next, failure: $failure);
    }

    /**
     * Goes on with what other workers left: the invocations whose lease ended, the one that waits longest first.
     *
     * @param int $limit how many it may take
     *
     * @return int how many it took; when that is less than the limit, nothing is left for now
     *
     * @phpstan-impure
     *
     * @throws CorruptRecordException   a record is damaged; the next call goes on with the others
     * @throws OpenTransactionException the connection of the store has an open transaction
     * @throws \Throwable               the store failed, and nobody knows what is left
     */
    public function recover(int $limit): int
    {
        $count = 0;
        while ($count < $limit && ($taken = $this->store->takeOver()) !== null) {
            ++$count;
            if ($taken->state === InvocationState::Unknown) {
                $this->reconcile($taken);
            }
        }

        return $count;
    }

    /** Asks for evidence once. Without it the invocation stays unknown until the next pass. */
    private function reconcile(InvocationCheckpoint $unknown): void
    {
        $evidence = $failure = $refused = null;
        try {
            $evidence = $this->authority->lookup($unknown->identity, $unknown->binding);
        } catch (\Throwable $failure) {
            $refused = Disruption::AuthorityFailed;
        }

        if ($evidence !== null) {
            $refused = match ($this->store->reconcile($unknown, $evidence)) {
                PersistenceOutcome::Conflict, PersistenceOutcome::Denied => Disruption::EvidenceRefused,
                default => null,
            };
        }
        if ($refused !== null) {
            $this->report(reason: $refused, identity: $unknown->identity, tenantId: $unknown->binding->tenantId, failure: $failure);
        }
    }

    /** Stores the request. When its key or an id is taken, the answer says by what. */
    private function register(InvocationCheckpoint $proposed): ?ExecutionResult
    {
        $outcome = $this->store->register($proposed);
        if ($outcome === PersistenceOutcome::Inserted) {
            return null;
        }

        if ($outcome !== PersistenceOutcome::Replayed) {
            return new ExecutionResult(ExecutionReason::Conflict);
        }

        $holder = $this->store->holder($proposed);

        return new ExecutionResult(reason: ExecutionReason::Repeated, state: $holder?->state, stored: $holder !== null, reference: $holder?->reference);
    }

    /** Stores the approval, claims the dispatch and asks again, or says why the effect must not run. */
    private function dispatch(PreDispatchGate $gate, InvocationCheckpoint $proposed): Dispatch|ExecutionReason
    {
        $authorized = $gate->refusal() ?? $this->store->commit($proposed, InvocationState::Authorized) ?? ExecutionReason::TakenOver;
        if ($authorized instanceof ExecutionReason) {
            return $authorized;
        }

        $dispatch = $this->store->claim($authorized) ?? ExecutionReason::TakenOver;
        if ($dispatch instanceof ExecutionReason) {
            return $dispatch;
        }

        // Asked again as the last thing before the effect, because a permission can be withdrawn while the store writes.
        return $gate->refusal() ?? (($this->now)() < $dispatch->deadline ? $dispatch : ExecutionReason::Expired);
    }

    /**
     * Ends the invocation without the effect.
     *
     * After a write that failed nobody knows which record the store holds, so
     * each one that this call can have written is tried. That is safe because
     * this call stored the request: no other one runs its effect.
     */
    private function refuse(InvocationCheckpoint $proposed, ExecutionReason $reason, ?\Throwable $failure): ExecutionResult
    {
        $end = $reason === ExecutionReason::PolicyRefused ? InvocationState::Denied : InvocationState::CancelledLocal;
        $isStored = false;
        $lost = null;
        try {
            for ($held = $proposed; $held !== null && !$isStored; $held = $held->after(InvocationState::Authorized) ?? $held->after(InvocationState::Running)) {
                $isStored = $this->store->commit($held, $end) !== null;
            }
        } catch (\Throwable $lost) {
            $isStored = false;   // recovery ends the invocation
            $this->report(reason: Disruption::CheckFailed, identity: $proposed->identity, tenantId: $proposed->binding->tenantId, failure: $lost);
        }

        return new ExecutionResult(reason: $reason, state: $end, stored: $isStored, failure: $failure ?? $lost);
    }

    /**
     * Runs the effect and stores its end. From here on nothing is an exception, because the caller has to learn what happened.
     *
     * @param array<string, mixed> $arguments
     * @param Closure(array<string, mixed>, DateTimeImmutable): EffectOutcome $effect
     */
    private function run(Dispatch $dispatch, array $arguments, Closure $effect): ExecutionResult
    {
        $running = $dispatch->running;
        $failure = $lost = null;
        try {
            $outcome = self::call(effect: $effect, arguments: $arguments, deadline: $dispatch->deadline);
            // A success is a fact, whenever it comes. "It did not happen" is after the deadline most often a timeout.
            if ($outcome->state !== InvocationState::Succeeded && ($this->now)() >= $dispatch->deadline) {
                $outcome = EffectOutcome::unknown($outcome->result);
            }
        } catch (\Throwable $failure) {
            $outcome = EffectOutcome::unknown();
            $this->report(reason: Disruption::EffectFailed, identity: $running->identity, tenantId: $running->binding->tenantId, failure: $failure);
        }

        try {
            $isStored = $this->store->commit(held: $running, next: $outcome->state, reference: $outcome->reference) !== null;
        } catch (\Throwable $lost) {
            $isStored = false;   // recovery asks for evidence
        }
        if (!$isStored) {
            $this->report(reason: Disruption::EndNotStored, identity: $running->identity, tenantId: $running->binding->tenantId, failure: $lost);
        }

        return new ExecutionResult(
            reason: ExecutionReason::EffectRan,
            state: $outcome->state,
            stored: $isStored,
            result: $outcome->result,
            reference: $outcome->reference,
            failure: $failure ?? $lost,
        );
    }

    /** Tells the application. */
    private function report(Disruption $reason, InvocationIdentity $identity, ?string $tenantId, ?\Throwable $failure): void
    {
        if ($this->listener === null) {
            return;
        }

        try {
            ($this->listener)(new InvocationDisrupted(
                identity: $identity,
                tenantId: $tenantId,
                reason: $reason,
                // Not ::class, which holds the path of the file when the class has no name.
                failureClass: $failure === null ? null : get_debug_type($failure),
            ));
        } catch (\Throwable) {
            // A listener that fails changes nothing: the caller still has to learn what happened.
        }
    }

    /**
     * Its return type makes an exception of an effect that returns something else.
     *
     * @param Closure(array<string, mixed>, DateTimeImmutable): EffectOutcome $effect
     * @param array<string, mixed> $arguments
     */
    private static function call(Closure $effect, array $arguments, DateTimeImmutable $deadline): EffectOutcome
    {
        return $effect($arguments, $deadline);
    }
}
