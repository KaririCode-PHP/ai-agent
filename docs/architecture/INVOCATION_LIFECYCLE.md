# Life of an invocation

This page says which states an invocation can have, who may change them, and what happens after a crash, for version
0.1.0. The reasons are in [ADR-002](../adr/ADR-002-one-attempt-per-invocation.md), the requirements in
[KC-AI-011](../spec/KC-AI-011.md).

## States

| State | Meaning |
| --- | --- |
| `proposed` | The request is stored under its idempotency key. Nothing was decided yet |
| `authorized` | The policy allowed it |
| `running` | One worker claimed the dispatch. From here on the effect may have happened |
| `unknown` | Nobody knows whether the effect happened |
| `succeeded` | The effect happened |
| `failed` | The effect did not happen, and it cannot happen any more |
| `denied` | The policy refused it. Nothing was sent |
| `cancelled_local` | It ended before anything was sent |
| `cancelled_remote` | The provider confirmed that it cancelled the call |

The last five are final: nothing changes them. A cancellation does not undo an effect that already happened.

```mermaid
stateDiagram-v2
    [*] --> proposed
    proposed --> authorized
    proposed --> denied
    proposed --> cancelled_local
    authorized --> running: claim
    authorized --> cancelled_local
    running --> succeeded
    running --> failed
    running --> denied
    running --> cancelled_local
    running --> cancelled_remote
    running --> unknown
    unknown --> unknown: no evidence yet
    unknown --> succeeded: evidence
    unknown --> failed: evidence
```

## Who may make a change

The holder is the worker that stored the invocation, or the last one that took it over. Its hold ends with its lease,
and each of its writes renews the lease.

| From | To | Who | When |
| --- | --- | --- | --- |
| `proposed` | `authorized` | The holder | The policy allows it |
| `proposed` | `denied` | The holder | The policy refuses it |
| `proposed`, `authorized` | `cancelled_local` | The holder | The person, the tenant or the time does not fit any more, or a check failed |
| `proposed`, `authorized` | `cancelled_local` | Another worker, after the lease | It was never claimed, and with this change it cannot be claimed |
| `authorized` | `running` | The holder | It claims the dispatch. Only one claim can succeed |
| `running` | `succeeded` | The holder | The effect says that it happened, also after its deadline |
| `running` | `failed`, `cancelled_remote` | The holder | The effect says so before its deadline |
| `running` | `denied`, `cancelled_local` | The holder | It claimed the dispatch and then did not call the effect: the policy refused it, or something else prevented it |
| `running` | `unknown` | The holder | See [After the effect](#after-the-effect) |
| `running` | `unknown` | Another worker, after the lease | It can know nothing else |
| `unknown` | `unknown` | Another worker, after the lease | It takes its turn to ask for evidence |
| `unknown` | `succeeded`, `failed` | Whoever brings evidence | See [Evidence](#evidence) |

Every other change is refused. A holder that lost its invocation can write nothing any more.

## Before the effect

`InvocationExecutor::execute()` does all of it in one call.

1. The request is stored under its key: `proposed`. Without an authenticated person of a tenant nothing is stored.
2. The person, the tenant and the expiry are compared with the live context, and the policy is asked. Then the
   comparison is repeated, because the policy takes time: `authorized` or `denied`.
3. The dispatch is claimed: `running`. The claim gives the effect a deadline.
4. All of step 2 is done again, because a permission can be withdrawn while the store writes. The deadline is compared
   too, because all of this takes time.
5. The effect runs, with the arguments that were approved and with the deadline. No transaction is open.
6. The end is recorded.

A refusal in steps 2 to 4 ends the invocation in the same call: `denied` when the policy refuses, `cancelled_local` in
every other case. A clock that goes back later cannot revive it. A policy, a clock or a store that fails refuses too.
When the store cannot record the refusal, recovery ends the invocation. After the claim recovery cannot know that nothing
was sent, so the invocation is `unknown` then.

Two mistakes are exceptions and not answers, and nothing runs then: the record that holds the key is damaged, or the
connection of the store has an open transaction or autocommit off. Somebody has to correct them first.
PostgreSQL refuses every statement of a transaction that has failed, so there the answer can be `Unavailable` instead,
with what the database said.

The person and the tenant come from the authenticated context alone: the subject of the identity and its claim
`tenant_id`. Nothing that a model wrote can change them.

The arguments are copied when the proposal is made. The digest is that of the copy, the policy judges the copy, and the
effect receives it, so nobody can change them on the way.

## After the effect

| The effect | The invocation |
| --- | --- |
| Says that it happened | `succeeded`, also after the deadline: a success is never lost |
| Says before the deadline that it did not happen and cannot happen any more | `failed` |
| Says before the deadline that the provider cancelled it | `cancelled_remote` |
| Says one of the last two after the deadline | `unknown`, because such an answer is most often a timeout that was taken for a failure |
| Does not know, throws an exception or returns something else | `unknown` |

The caller learns what the effect said, also when the store does not hold it: another worker took the invocation over,
or the database failed. The answer says so. What happened then comes back as evidence.

## After a crash

| The process died | What is stored | What recovery makes of it |
| --- | --- | --- |
| Before step 1 ended | Nothing | Nothing. The request can come again under the same key |
| After step 1 or 2 | `proposed` or `authorized` | `cancelled_local` |
| After step 3, before the effect | `running` | `unknown`, and then what the evidence says |
| During the effect, or before step 6 ended | `running` | `unknown`, and then what the evidence says |
| After step 6 | The end | Nothing |

The third and the fourth row look the same in the store, so recovery never guesses and never runs the effect.

## Recovery

`InvocationExecutor::recover()` takes the invocations whose lease ended, one after the other, the one that waits longest
first. A scheduler calls it, for example once a minute. Several workers may call it at the same time: each invocation
goes to one of them.

| Found | What recovery does |
| --- | --- |
| `proposed`, `authorized` | Ends it as `cancelled_local`. Nothing was sent, and now nothing can be |
| `running`, `unknown` | Makes it `unknown`, and asks the `ReconciliationAuthority` of the application once |

It needs no authenticated person. The authority gets the ids, the person, the tenant and the target of the record, and
asks the provider with them.

Each time counts as one pass. When the authority has no evidence, or fails, the invocation stays `unknown` until the
next pass. The second pass comes one lease after the first one, and then the wait doubles, up to a day. With the default
limits the tenth pass comes about eight and a half hours after the crash, and the 14th, the last one, after about three
and a half days. So a provider that was down for a weekend is still asked, with few calls.

After the last pass the invocation stays `unknown` and waits for a person. This statement finds it. Its parameter is the
number of passes:

```sql
SELECT tenant_id, invocation_id, idempotency_key, attempt_id, target_tool, running_at
FROM kc_ai_agent_checkpoint
WHERE phase = 'unknown' AND fence > ?;
```

What the person finds out goes the same way as all evidence: the authority says it, for example from a table of the
application where it looks first. Allow one more pass in `InvocationLimits`, and `recover()` ends the invocation when
the wait after the last pass is over, which takes a day at most.

A record that is damaged stops the call with an exception that names it. It moves back by a day, so the next call goes
on with the others.

## What the application learns about failures

The answer of `execute()` has the first exception that the library caught, from the policy, the store or the effect. It is
for the log of the application alone, because it can hold a statement of the database or data of the provider. The
library never stores it.

A closure of the application can listen. It gets one `InvocationDisrupted` for each of these failures:

| Reason | What happened | The invocation |
| --- | --- | --- |
| `CheckFailed` | The context, the policy, the clock or the store failed before the effect, which did not run | Ends as `cancelled_local`, or was never stored |
| `EffectFailed` | The effect threw an exception or returned something else, or the clock failed after it | `unknown` |
| `EndNotStored` | The effect ran, and the store does not hold its end: another worker took over, or the database failed | Recovery asks for evidence |
| `AuthorityFailed` | The authority threw an exception | Stays `unknown` until the next pass |
| `EvidenceRefused` | The authority named a reference of another invocation, or one that contradicts what is stored | Unchanged |

The event has the ids, the tenant, the reason and the class of the exception. It never has the text of the exception, the
arguments or the result, because events go to places where these do not belong. A refusal of the policy, an expiry and a
conflict are answers, not failures, and make no event. A listener that fails changes nothing.

## A request that comes again

| Found under the key | Answer |
| --- | --- |
| Nothing | The invocation starts |
| The same person, tenant, target and arguments | The state of that invocation. The effect does not run |
| Anything else | A conflict. The answer does not say what holds the key |

A new expiry, a new invocation id or a new attempt id does not make it another request. A new key with an invocation id
or an attempt id that the tenant already used is a conflict too.

An invocation keeps its key for good, also when it was denied or cancelled. The next try needs a new key. So where several
persons may ask for the same thing, the application asks its policy before the call too: otherwise somebody who may not
have it uses the key up, and the next person gets a conflict.

With the state comes the reference that the effect returned, if it returned one. The answer is never the result of the
effect, which the store does not keep.

## Evidence

Evidence is a reference that the provider can be asked about, such as a receipt or the entry of a ledger, together with
what it says: the effect happened, or it did not happen and cannot happen any more. A lookup that times out, or finds
nothing yet, is not evidence.

| The evidence | The invocation | Answer |
| --- | --- | --- |
| Speaks about an invocation in `unknown` | Ends as the evidence says. The evidence is kept | Saved |
| Says what is already stored | Unchanged. The evidence is kept | Replayed |
| Says the opposite of what is stored | Unchanged. The evidence is kept for a person to look at | Conflict |
| Speaks about an invocation in `proposed`, `authorized` or `running` | Unchanged. Nothing is kept | Conflict |
| Has a reference that belongs to another invocation of the tenant | Unchanged. Nothing is kept | Denied |

For every final state except `succeeded`, "it did not happen" is what is already stored, because the effect did not
happen in any of them.

A reference belongs to the first invocation that it was used for: as evidence, or as the id that its effect returned.
One receipt cannot prove two payments, so the second use is a mistake of the lookup. The end of an effect is stored even
when another invocation has its id already, because the effect did happen.

An effect that happened does not prove what it cost. Its cost belongs to the ledger of `kariricode/ai-platform`.
