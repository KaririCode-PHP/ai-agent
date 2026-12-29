# ADR-002: One invocation has one attempt, and one row says who may end it

- Status: Accepted
- Date: 2026-12-29

## Context

A model proposes an effect, such as the payment of invoice 42. The effect runs at a provider, outside the database of
the application, so no transaction can hold both. Three things go wrong there:

- The process dies between the effect and its record. Nobody in the application knows whether the payment happened.
- Two workers hold the same request. One runs the effect, and the other one writes what it believes.
- The same request arrives again, because a person pressed the button twice or a queue delivered a message twice.

The first draft of the store kept a checkpoint, an outbox and an inbox in separate tables. It had four faults:

- A worker that had sent nothing could record "not sent" while the payment of another worker was running. The
  application read that and paid again.
- Its rows held hashes only. The application had to keep the whole proposal somewhere else, and could not rebuild it
  after the authorization expired.
- It described a second attempt after a failure, and its table had no place for one.
- Evidence that contradicted the first evidence left no trace.

## Decision

### One attempt

One invocation is one proposal, one attempt and at most one dispatch. To try again is a new invocation, with a new
idempotency key and a new authorization, and the application decides it. The library never does.

| What the reconciliation finds | The invocation | A new try |
| --- | --- | --- |
| The effect happened, with evidence | `succeeded` | None |
| The effect did not happen and cannot happen any more, with evidence | `failed` | A new invocation, with a new key and a new authorization, if the application decides it |
| Nothing certain | stays `unknown` | None until evidence ends it |

### One row

One row holds what was approved, the state, and the worker that holds the invocation until its lease ends. Each change
of a worker is one write that names the revision and the fence that it saw, so of two writers one wins. Evidence is
written in a transaction that locks the row first.

The change to `running` is the claim of the dispatch. It is the last write before the effect, and only its winner may
run the effect. There is no separate intent.

### What runs

What runs is what was approved. The library copies the arguments, computes their digest itself, and hands the copy to
the policy and to the effect. A digest that the application passes beside the arguments could be that of other
arguments. A policy that sees the digest alone could not judge an amount.

### Who may say what

| State | The worker that holds the invocation | Another worker, after the lease ended |
| --- | --- | --- |
| `proposed`, `authorized` | The next step, `denied` when it was only proposed, or `cancelled_local` | `cancelled_local`: nothing was sent, and now nothing can be |
| `running` | How the effect ended, `denied` or `cancelled_local` when it did not call the effect after all, or `unknown` | `unknown`, and nothing else |
| `unknown` | Nothing | Nothing. Evidence ends it, whoever brings it |

A worker that lost the invocation can write nothing any more, not even the truth. Its result comes back as evidence.

Recovery takes over what a dead worker left and never runs the effect.

### Time

A claim gives the effect a deadline, and the lease is longer than that. A lease that is not longer than the effect is
refused. After the deadline only a success counts: it is a fact, whenever it comes. "It did not happen" is then most
often a timeout that was taken for a failure, so the invocation becomes `unknown`.

The number of times that recovery asks for evidence has a limit too. After it the invocation stays `unknown` and waits
for a person. Between two of them the wait doubles, up to a day: a constant wait would either give up during a short
outage of the provider or ask it thousands of times. The fence counts the passes, because each worker that takes the
invocation over raises it by one.

A refusal just before the effect ends the invocation in the same call. A clock that goes back cannot revive it. The
policy is asked for the second time after the claim, because the claim is a write that can wait for a lock: a permission
that was withdrawn during it still prevents the effect. The time of that answer counts against the deadline.

Each state keeps the time at which it was reached. A time is written once.

### What is an answer, and what is an exception

What prevents the effect is an answer with a reason: a correct program has to expect it. A damaged record and an open
transaction of the application are exceptions, because somebody has to correct them and asking again does not help.
Recovery also throws when the store fails: "nothing is left" would be a false answer.

The answer carries the first exception that the library caught, for the log of the application, and an event carries only
its class. The policy and the authority of the application can fail in ways that this library does not know, and hiding
that would make a mistake look like an outage.

### What the store keeps

- The four ids, the person, the tenant, the action, the resource, the tool, the digest of the arguments and the expiry.
  A process with nothing in memory rebuilds the record from them.
- A hash over those fields. It shows a row that was changed by hand or damaged, and such a row is refused with an
  exception. It does not stop somebody who can write to the table. A row whose hash is right is read as it is: a rule
  that becomes stricter in a later version does not make old rows unreadable.
- The state, the times, and a reference to what proves the end: an id that the effect returned, or the evidence.
- Each piece of evidence, also the one that contradicts the stored end: the reference, the invocation, and the times
  when it said for the first time that the effect happened or that it did not.

It never keeps the arguments, the result of the effect or the text of a failure. A second caller learns the state. An
application that wants to give the earlier answer again stores it itself, inside the effect.

### How long, and how to delete

The library deletes nothing. The application deletes finished invocations when their requests cannot come again: once a
row is gone, its key is new, and the same request would run the effect a second time. An invocation in `running` or
`unknown` is never deleted because of its age.

The order is always evidence first. One tenant goes by `tenant_key`, which is the SHA-256 of the tenant id in lowercase
hexadecimal digits:

```sql
DELETE FROM kc_ai_agent_evidence WHERE tenant_key = ?;
DELETE FROM kc_ai_agent_checkpoint WHERE tenant_key = ?;
```

Do not select it by `tenant_id`. Some databases compare text without looking at upper and lower case, and `acme` would
then delete `ACME` too.

Old invocations go by `ended_at`, in microseconds since 1970. An invocation that did not end has no such time, so these
statements never reach it:

```sql
DELETE FROM kc_ai_agent_evidence WHERE EXISTS (
    SELECT 1 FROM kc_ai_agent_checkpoint AS old
    WHERE old.tenant_key = kc_ai_agent_evidence.tenant_key
        AND old.invocation_key = kc_ai_agent_evidence.invocation_key
        AND old.ended_at < ?
);
DELETE FROM kc_ai_agent_checkpoint WHERE ended_at < ?;
```

## Consequences

- The library promises at most one dispatch. It does not promise exactly one effect: that needs a provider that knows
  the idempotency key or can be asked afterwards.
- A lease cannot stop an effect that is running. If an effect ignores its deadline, and the provider says "it did not
  happen" too early, the invocation ends as `failed` although the effect happened.
- An invocation costs four writes, each committed by itself. A plain read does not need them.
- A result that comes after another worker took over is lost for the record. It comes back only as evidence, so an
  application whose provider cannot be asked has to settle `unknown` by hand.
- Rows hold the id of a person. They need a period of retention, which only the application knows.

## Alternatives Considered

- **An outbox beside the checkpoint.** Rejected: an outbox hands a message to another process. Here the process that
  writes the intent also runs the effect, so the second table repeats the row, and the two can disagree about who
  claimed the dispatch.
- **Receipts and an inbox.** Rejected: they were a second way to claim, and it allowed a dispatch that had no record.
  Messages that arrive twice belong to the `Inbox` of `kariricode/queue`.
- **`kariricode/idempotency` alone.** It is the better choice when the effect is a row of the application's own
  database: the key, the effect and the result then commit together. It does not know the person, the target or the
  expiry of an authorization, and nothing in it lists what a dead process left.
- **A second attempt inside the invocation.** Rejected: after `unknown` it could pay twice, and after `failed` it needs
  a new authorization, which is what a new invocation is.
- **A lease that is renewed while the effect runs.** Rejected: PHP cannot renew it while the effect blocks. A lease that
  is longer than the deadline needs no renewal.
- **Hashes in the store and the proposal in the application.** Rejected: it needs a second durable copy, and nothing
  can rebuild the proposal after its expiry.
- **The result of the effect in the store.** Rejected: it can hold personal data that this library knows nothing about.

## References

- [KC-AI-011](../spec/KC-AI-011.md), requirements R01 to R10.
- [Life of an invocation](../architecture/INVOCATION_LIFECYCLE.md).
- [ADR-001](ADR-001-derived-waiting.md): waiting is computed, never stored.
- [Martin Kleppmann, How to do distributed locking](https://martin.kleppmann.com/2016/02/08/how-to-do-distributed-locking.html):
  why a lease needs a fence.
- [Stripe, Idempotent requests](https://docs.stripe.com/api/idempotent_requests): the same key with other parameters is
  an error.
- [CaMeL](https://arxiv.org/abs/2503.18813): why what a model reads must not decide what runs.
