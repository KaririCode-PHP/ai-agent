# A1 binding and checkpoint candidate

Status: internal development slice; no runtime admission or durable store.

This slice follows the accepted shared-mechanism ADR-002, the KC-AI-011
invocation lifecycle and KC-AI-008 authorization rules. It uses the actual
published Contract 2.17.2 `Identity` and `ContextStorage` types and Serializer
3.3.0 `CanonicalJson` for the request envelope. It adds no authorizer, parser,
storage adapter, transport, exception registry entry or production effect.

## Binding boundary

The target names an action, resource, tool and complete lowercase SHA-256
argument digest. The argument digest must come from the trusted strict-reader
and canonicalization boundary. This slice does not parse arbitrary tool
arguments or establish the provenance of a supplied digest.

The binding reads the current authenticated Identity via ContextStorage. This
limited profile requires the verified string tenant_id claim; missing,
anonymous, empty, malformed or oversized identity fails closed. Actor and
tenant are never taken from a target or model. A richer tenant-context adapter
for host-selected tenants and real authorization policies is outside this
slice. ContextStorage and its populated Identity are trusted host inputs.

The immutable request envelope binds actor, tenant, action, resource, tool and
argument digest and hashes their canonical JSON. The independent existing
fixture is a positive oracle. Expiry is checked exclusively (now must be
strictly before expiry) and is not part of semantic request identity. A new
expiry cannot implicitly extend the previous binding. The request comparison
uses the actual six fields, not a digest alone.

An authorization binding does not establish a grant. The transient recheck
reads the context again and compares it with the current target and clock.
The checkpoint refuses candidate transitions for authorization or committed
dispatch intent if this recheck is missing, expired or mismatched. Even a
matching recheck is not sufficient to execute the effect: the integrated host
must independently validate the classified observation, reauthorize the current
identity under the actual policy, check approval and reserve budget at the
effect boundary. Dates come from the trusted host clock.

## Checkpoint preparation

The proposed checkpoint has a stable invocation, correlation, tenant-scoped
idempotency and attempt identifier, the bound request, Proposed state, and
revision zero. State and revision changes build a new immutable snapshot.
A revision mismatch or illegal transition returns an explicit negative
decision. Native integer revision arithmetic refuses overflow. No method
allows an arbitrary state to be written into the original snapshot.

Replay identity compares tenant and key before request equivalence. Same key
within the same tenant but changed actor, target or argument digest conflicts;
a different tenant is a different key scope, not evidence of authorization.
An identical request still conveys no right to replay an effect or read a
stored result.

CheckpointProposal describes an attempted change, not a saved row. Two
threads or processes can independently prepare conflicting candidates from
the same snapshot. The test deliberately demonstrates this. Only an atomic
compare-and-swap write in a future durable store can choose a winning candidate.
No store port is invented before a concrete adapter is available. Revision
exhaustion is tested at the native integer boundary; reconstitution of persisted
checkpoints and a true race are future persistence requirements.

| Requirement | Development evidence | Unresolved |
| --- | --- | --- |
| KC-AI-011-R06 / KC-AI-008-R01–R03 | Missing/anonymous context, tenant/actor/action/resource/tool/digest changes, expiry and required binding recheck | Actual policy reevaluation, revocation races, trusted tenant adapter |
| KC-AI-011-R07 / NEG-04 | Stable request/key comparison, immutable candidate, explicit stale revision, overflow protection | Durable unique key, atomic CAS, cooperative fencing |
| KC-AI-011-R01 | Existing lifecycle matrix and guarded checkpoint transition tests | Durable bounded execution, actual effect execution |
| KC-AI-011-R09 | Exact digest and character/Unicode bounds; published canonical JSON envelope | Strict full wire parser, evidence resolver and provenance |

No G2/G3 or owner-controlled G6 admission has been granted. The component
still does not run an integrated request path or report a quantitative speed
claim. Applicable development checks use the pinned official DevKit.

## Equivalent acceptance mutation

The out-of-range byte prefilter rejects a string before UTF-8 validation when
its byte length is greater than four times the character bound. Incrementing
four to five changes only the amount of malformed or oversized input examined,
not the acceptance set: every valid UTF-8 code point occupies at most four
bytes, and the subsequent encoding and character-length checks still reject
all invalid or excessive input. Keep the tighter prefilter for resource
protection. No mutator exclusion or score adjustment is applied.

## Mutation review of the UTF-8 prefilter

At ad1795b the surviving IncrementInteger mutant in InvocationText changes
the preliminary byte ceiling from four to five times the character limit.
A valid UTF-8 scalar takes one to four bytes. Any valid input above four
times the limit necessarily exceeds the character limit checked by mb_strlen.
Invalid input fails mb_check_encoding. For the positive bounded limits used
by the callers, the mutant therefore changes work on rejected input but
cannot change the Boolean result. Keep the stricter prefilter and include
the survivor in the reported score. This argument covers functional
equivalence only and makes no timing claim.
