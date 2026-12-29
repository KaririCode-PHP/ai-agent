# KC-AI-011: One governed invocation of an effect

What `kariricode/ai-agent` 0.1.0 has to do when an application runs an effect that a model proposed, and how a test
shows it.

## Scope

An invocation is one proposal, one attempt and at most one dispatch, with a durable record, recovery after a crash and
reconciliation of what stayed uncertain.

The library does not call a model, choose a tool, plan steps or loop over answers. The application does that, or
another library. Three requirements of this specification are not part of 0.1.0, and each one says so.

## Requirements

- **KC-AI-011-R01** The implementation MUST accept only the changes of state that
  [Life of an invocation](../architecture/INVOCATION_LIFECYCLE.md) lists, from the worker that it names. A final state
  MUST NOT change. The time of an effect and the number of times that recovery asks for evidence MUST have a limit.
- **KC-AI-011-R02** A proposal MUST NOT reach its effect by itself: only `InvocationExecutor::execute()` runs one. It
  MUST compute the digest from the arguments, and the effect MUST receive those same arguments.
- **KC-AI-011-R03** The implementation MUST store each change before the step that depends on it. A process with nothing
  in memory MUST be able to continue the record, also after the authorization expired.
- **KC-AI-011-R04** The implementation MUST require an approval for the effects that a policy names. *Not in 0.1.0: the
  policy of the application can refuse such an effect.*
- **KC-AI-011-R05** An invocation whose outcome is uncertain MUST stay `unknown` until evidence ends it.
  `InvocationExecutor::recover()` MUST find it after a crash and ask for evidence, and MUST NOT run the effect. Evidence
  that contradicts what is stored MUST be kept.
- **KC-AI-011-R06** The implementation MUST bind the authenticated person, the tenant, the action, the resource, the
  tool, the digest of the arguments and the expiry to the authorization. `InvocationExecutor::execute()` MUST compare
  them with the live context and ask the policy again immediately before the effect. A failure of the policy, the clock
  or the store before the effect MUST refuse it. Each failure that the library catches, there and in recovery, MUST
  reach the application as an event that holds no text of the failure.
- **KC-AI-011-R07** The implementation MUST store the idempotency key with its request before the effect. It MUST refuse
  the key for another request, and answer the same request with the state of the invocation that holds it. A worker that
  did not claim a dispatch MUST NOT be able to say how it ended, only that nobody knows.
- **KC-AI-011-R08** An uncertain effect MUST NOT release or settle the budget that was reserved for it. *Not in 0.1.0:
  the ledger is in `kariricode/ai-platform`, and this library neither reads nor writes it.*
- **KC-AI-011-R09** The implementation MUST validate the invocation and reconciliation messages that it exchanges with
  other systems, without converting types. *Not in 0.1.0: the library exchanges no such messages.*
- **KC-AI-011-R10** Evidence MUST belong to the tenant and to the invocation that it ends. The arguments of a tool and
  other external content MUST NOT change the identity, the tenant or the scope.

## Form of the values

| Value | Form |
| --- | --- |
| Invocation id, correlation id, attempt id, person, tenant, action, tool | 1 to 128 characters |
| Resource | 1 to 512 characters |
| Idempotency key | 16 to 255 of the characters `A-Z a-z 0-9 . _ ~ -`, the form that `kariricode/mcp` asks for too |
| Arguments | What JSON holds without a change, up to 512 levels: objects, lists, text, `true`, `false`, `null`, and numbers that a double holds exactly |
| Expiry | Not before 1970 |
| Reference: evidence, or an id that the effect returned | 1 to 255 characters |

A text is valid UTF-8, and outside the arguments it has no control characters: one database cuts a text at a NUL, and
another one keeps it whole. A value of another form MUST be refused before anything is stored. Only a reference that the
effect returned in another form is left out instead, because the effect has already happened.

## What can go wrong

An effect that runs twice; a process that dies after the effect and before its record; a worker that comes back after
another one took over; a request that is sent again; a permission that is withdrawn between the decision and the
effect; content from outside that tries to change the person or the tenant; evidence that belongs to another tenant.

What a model writes and what a document says are untrusted. A valid document, a hash or a signature does not prove that
an effect happened.

## Verification

Each requirement of 0.1.0 has a test. [`traceability.csv`](../../tests/traceability.csv) names the classes.

| Requirement | Test | What it shows |
| --- | --- | --- |
| KC-AI-011-R01 | KC-AI-011-T01 | Every other change is refused, final states stay, and recovery stops to ask |
| KC-AI-011-R02 | KC-AI-011-T02 | A changed argument does not reach the effect |
| KC-AI-011-R03 | KC-AI-011-T03 | A process that is killed at any step leaves a record that another process ends correctly. A value of another form is refused |
| KC-AI-011-R04 | None | Not in 0.1.0 |
| KC-AI-011-R05 | KC-AI-011-T05 | Whatever process dies, and whenever, the record ends with the truth and the effect runs at most once. Contradicting evidence is kept |
| KC-AI-011-R06 | KC-AI-011-T06 | Another person, tenant, target or argument, an expiry, a refusal or a failure prevents the effect, and each failure is one event |
| KC-AI-011-R07 | KC-AI-011-T07 | One of many workers wins, and a worker without the claim cannot end a dispatch |
| KC-AI-011-R08 | None | Not in 0.1.0 |
| KC-AI-011-R09 | None | Not in 0.1.0 |
| KC-AI-011-R10 | KC-AI-011-T10 | Another tenant sees nothing, and evidence of another invocation is refused |

The tests of the store run on every database that the library names. They use synthetic data and no secret.

## ARFA 1.3

This is what the library does for each principle at level 1. The level itself is declared in `composer.json`, when the
maintainer decides it.

| Principle | Where it is |
| --- | --- |
| P1, immutable state | Every value, answer and event is `final readonly`. A worker changes an invocation by one conditional `UPDATE`, which names the revision and the fence that it saw. Evidence ends one in a transaction that locks the row first |
| P2, a pipeline that runs in one request | `execute()` stores, asks, claims, asks again, runs and records, in this order and in one call |
| P3, rules that follow the numbers | Not here; level 1 only recommends it. The limits are values that the application sets |
| P4, independence of protocols | The policy, the store and the authority are interfaces, and the values know no database. SQL is only in `src/Integration` |
| P5, observability of each request | In part. Each failure is an event, and the row of a request has its correlation id and the time of each state. A success, a refusal and a pass of recovery are answers to the caller and no event |
