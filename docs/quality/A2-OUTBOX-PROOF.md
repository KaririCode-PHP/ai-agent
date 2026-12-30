# A2 atomic outbox and cooperative inbox development proof

Status: development proof only; no dispatch executor, real external tool,
broker, approval mechanism, durable runtime mapper or release admission.

The approved A2 slice requires dispatch through a durable intent and recovery
at crash boundaries (KC-AI-011-R03, R07; AGENT-NEG-14; REUSE-NEG-02).
[A1 persistence proof](A1-PERSISTENCE-PROOF.md) already demonstrates tenant
uniqueness and compare-and-swap on a disposable SQLite/PostgreSQL fixture.
This slice extends it with an outbox for the classified dispatch-intent
transition and an inbox for a deliberately cooperative local target.

Database 5.1.1 remains a development dependency; its current production
admission is blocked. No source code under the production namespace changes.
All new DDL and adapters are test fixtures. Authenticating a context, evaluating
real authorization or approval, obtaining a committed budget reservation,
building a production mapper and assigning independently verified observations
remain outside the proof.

## Transaction boundaries

The existing proof store advances the authorized checkpoint to running and
inserts one outbox row in the **same outer transaction**. Both writes bind
tenant, invocation, attempt, idempotency key, canonical request hash and
dispatch revision. A failed insertion throws inside the transaction, so
neither write commits. A stale checkpoint CAS cannot enqueue another intent.
The proof uses a synthetic observation; a committed outbox row is not an
authorization grant or a receipt of an executed remote effect.

The cooperative consumer uses one actual Database Connection transaction.
Its first write conditionally inserts the inbox marker from the matching
**pending** outbox and **running** checkpoint, checking the stored dispatch
revision and immutable request fields. The tenant/attempt inbox key is unique.
If inserted, it increments a synthetic local counter, then acknowledges the
outbox, all in the same transaction. If an insert is refused, exact matching
acknowledgement, inbox receipt and a counter of one permit only Replay; a
missing, mismatched or inconsistent marker is a non-permissive outcome.
A pending intent whose persisted checkpoint is unknown is not delivered
blindly. A changed tenant, actor, expired context or corrupted persisted
binding cannot produce a local effect.

A counter write, receipt and acknowledgement commit atomically on one
cooperative database. This is deliberately **not exactly-once delivery across
an independent broker or an external provider**, not a queue implementation,
not proof of fencing, not a verifier for authoritative settlement, and not a
claim that an invocation is complete. The synthetic counter's acknowledgement
leaves the invocation in running; only independently verified completion or
reconciliation may advance its state or settle its budget.

## Failure and race evidence

The DevKit integration tests exercise atomic enqueue rollback, stale enqueue
conflict, one synthetic delivery followed by replay, throw after local counter
before acknowledgement (transaction rollback), changed authenticated context,
corrupted immutable binding, unknown-state non-delivery, and an acknowledgement
without a matching receipt.

The actual database process proof extends the A1 lanes with 4 and 16 workers
competing to deliver the same durable intent; exactly one commits the counter
and the others observe replay, with a separate reader validating the persisted
inbox, acknowledgement and counter. It also terminates a synthetic worker
with SIGKILL after each of these four boundaries:

- Checkpoint and outbox writes, before commit: neither write persists.
- Checkpoint and outbox commit, before delivery: reopening observes pending
  and one cooperative delivery.
- Inbox and local counter writes, before acknowledgement and commit:
  neither local write persists; reopening permits one cooperative delivery.
- Inbox, local counter and acknowledgement commit: reopening observes replay
  and no duplicate counter.

The bounded worker supervision and real database tests are development
controls, not a production runtime supervisor. Runtime gates still require
the owner policy, actual authorization and budget contracts, trusted final
observations, production hydration, durable dispatch/reconciliation and
independent security/architecture review.

Use the existing disposable-db proof entry point; it now executes A1 and A2:

```bash
php tests/Integration/prove-checkpoint.php sqlite
```

For a separately provisioned isolated PostgreSQL server, the [A1 proof](A1-PERSISTENCE-PROOF.md)
documents the opt-in. CI runs both engines on both supported PHP versions.
