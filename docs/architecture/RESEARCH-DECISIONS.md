# Research decisions and acceptance boundaries

Status: normative draft supplement; runtime admission remains NOT_RUN.

## Distributed effects

Use transactional intent and outbox where the local store supports atomic persistence. Delivery is at least once; cooperative consumers need durable inbox deduplication. Fencing is mandatory only where the protected resource atomically rejects stale writers. External providers without that capability require explicit idempotency and reconciliation policy. Never infer absence from a timeout, lease expiry or local cancellation.

Unknown is nonterminal. Reconciliation may confirm success, confirmed absence, or continued uncertainty. A confirmed absence closes the original attempt; a new attempt requires fresh authorization and budget and an explicit retry policy. Do not reopen an absorbing terminal record. Keep accounting reconciliation independent of effect reconciliation.

## Acceptance

Inject crashes before dispatch, after dispatch and before local acknowledgement; replay outbox messages; race stale workers and revoke grants before effects. Require zero duplicate effects for cooperative targets and zero blind retries for ambiguous noncooperative targets. Measure recovery time without promising bounded resolution when the remote system cannot provide evidence.

## Sources

- [Martin Kleppmann: How to do distributed locking](https://martin.kleppmann.com/2016/02/08/how-to-do-distributed-locking.html)
- [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests)
- [CaMeL](https://arxiv.org/abs/2503.18813)
