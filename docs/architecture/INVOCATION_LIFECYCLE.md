# Invocation lifecycle and reconciliation

Normative design draft 0.3.0. The JSON documents define local record shape, not
authority or state transition semantics.

## State machine

| Source | Destination | Required condition |
| --- | --- | --- |
| proposed | authorized | Policy verifies the complete, immutable authorization binding |
| proposed or authorized | denied | Scope, policy or required approval fails |
| proposed or authorized | cancelled_local | The runtime establishes the request has not been sent |
| authorized | running | Recheck binding and approval, reserve budget, persist invocation and dispatch intent |
| running | succeeded | Verified completion of the dispatch |
| running | failed | Deterministic failure, with external outcome and side effects established |
| running | cancelled_local | Dispatch is proven absent and no external effect remains possible |
| running | cancelled_remote | Authoritative cancellation confirms that the target cannot still execute |
| running | unknown | Timeout, network failure, crash, partial response or uncertain cancellation after dispatch |
| unknown | succeeded | A valid reconciliation independently confirms success |
| unknown | failed | A valid reconciliation independently confirms absence of the external effect |

A record that remains unknown can be escalated with a reconciliation record but
its state does not change. The unknown state is nonterminal and prohibits direct
transitions to running, succeeded, or failed. Only the two documented transitions
with independently verified reconciliation may conclude it. Succeeded, failed,
denied and both confirmed cancellation states are terminal and absorbing.
Cancellation does not imply reversal of already committed effects or absence of
charges; accounting follows its independent ledger.

Bound wall-clock time, iterations, bytes and tokens; enforce cancellation and
deadline outside the model. A local cancellation after transmission without
proof of a remote outcome must enter unknown, even if the caller has stopped
waiting.

## Authorization and identity

Identity and tenancy derive only from the authenticated context. The
`trust_boundary` field is a runtime-assigned invocation classification; it is
not a source-trust score, and external input cannot assign it or gain authority
through it. An authenticated identity with insufficient permission is denied.
Before every effect validate actor, tenant, action, resource, tool, canonical
argument digest and expiry against policy; recheck revocation. An approval is
additional evidence, not permission and not a replacement for authorization.
Policy-defined irreversible or privileged operations require out-of-band consent
and the applicable step-up controls before dispatch.

Pin an approved, interoperable canonicalization algorithm (candidate RFC 8785).
Reject duplicate JSON keys and invalid encodings before hashing; compute
SHA-256 digests as complete, lowercase 64-hex strings. The fixture request
envelope demonstrates actor, tenant, action, resource, tool and argument digest.
Any additional parameter changing the intended effect must enter the canonical
request. Transient attempt identity, transport retries and execution outcomes
do not enter the semantic request hash. The fixture uses only ASCII strings,
which are serialized deterministically in the schema oracle; it is not a
general-purpose canonicalization implementation.

## Checkpoints and idempotency

Persist the stable invocation ID and the tenant-scoped idempotency key bound to
the canonical request hash before dispatch. The attempt ID identifies a single
dispatch; an identical replay returns the stored state or result, and a different
request hash under the same key fails closed. Expiry or changed principal scopes
must not authorize a repeat. A lease does not prove that an older worker's
external operation never happened.

Use atomic compare-and-swap on the persisted revision. Fencing tokens are
required for local or cooperative targets which atomically reject stale writers.
The record permits null or absent fencing tokens because arbitrary external
services may not support them. The trusted execution policy, not model-supplied
metadata, determines whether fencing is mandatory. No exactly-once guarantee
is asserted across independent external services.

## Reconciliation

The reconciliation record identifies the same authenticated tenant, correlation,
target, idempotency key and attempt. A trusted resolver must check these
bindings, evidence provenance and scope, target semantics, freshness, and
concurrency revision before changing state. `confirmed_succeeded` and
`confirmed_absent` require an independently verifiable evidence reference.
A provider lookup, billing report, authenticated webhook or manual audit can
supply a source; its method name does not constitute proof. In particular, a
billing record need not prove the presence or absence of a tool effect.

If sufficient evidence cannot be obtained, emit `still_unknown_escalated`
without releasing the reservation or reissuing the request. A confirmed absence
does not implicitly authorize a new send; a new attempt must satisfy the normal
authorization and budget gates, preserve request identity and follow explicit
idempotency policy. A confirmed success does not automatically prove a charge.
For model usage, `accounting_status` must be supplied and a claim that the
ceiling was released requires authoritative accounting. The actual settlement
and any release are idempotent ledger transitions performed only after its
own verified evidence permits them. Record overruns; do not discard actual
costs or infer zero from missing usage.

## Draft compatibility

The v0.2.0 invocation example used an actor and argument digest but no durable
attempt or lifecycle state. The v0.3.0 reference generator included these
identifiers yet omitted authorization binding, called unknown a terminal state
and allowed arbitrary digest strings. This consolidated draft keeps the
authorization binding, makes request identity explicit and uses `state` rather
than `terminal_state`. A migration must preserve authenticated authority and
reconstruct missing records from trusted sources, not invent fields or treat
an old fixture as an approved observation. A runtime parser must not silently
accept both shapes or coerce scalar values. Draft 2020-12 classifies an integral
number by value; it is not sufficient to prove PHP integer type at the parsing
boundary. Reject duplicate object keys, preserve numeric representation, and
validate the trusted runtime integer type before using a revision or fence.

## Implementation boundary

These record schemas do not create PHP types or public Contract interfaces.
Before any coding, inspect the official Contract and component interfaces
at the pinned approved revision and reuse context, identity, authorization,
provider configuration and resilience boundaries. The candidate run state
and reconciliation semantics belong to this component. A shared public
interface should be introduced only after a demonstrated consumer and
approval under the ecosystem specification.
