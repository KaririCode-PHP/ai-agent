# A1 lifecycle policy development slice

Status: internal implementation, not a public API or runtime admission.

The accepted ADR-001 derives waiting from durable records; it does not add
states. KC-AI-011-R01 requires a bounded state machine. The lifecycle design
defines the nine wire states and their permissible transitions. This slice
implements the graph as a pure policy query. It can classify an established
fact, including a conclusive reconciliation or continued uncertainty, but does
not itself establish that fact.

| Requirement | Development evidence | Not demonstrated |
| --- | --- | --- |
| KC-AI-011-R01 / T01 | Unit matrix enumerates every state and observation; wire conformance test compares the state set. | Durable lifecycle, execution budgets and admission |
| KC-AI-011-R05 / NEG-05 | Unit matrix rejects direct transitions out of unknown and permits only confirmed outcomes or escalation. | Actual proof of reconciliation and authoritative accounting |
| KC-AI-011-R02, R03, R04, R06-R10 | No dispatch capability is implemented. | Authenticated context, budget, idempotency, CAS, fencing, persistence, approvals, provenance and external effects |

The observation enum is PHP-internal, not part of the wire contract. A caller
must independently establish each required condition; it cannot convert a model
proposal into an observation. A null state is a denied combination. Retaining
unknown on escalation is not a new attempt or release of a monetary ceiling.
The classifier neither writes checkpoint records nor grants execution permits.

The component code does not yet run on an application's request path and states
no performance number; an algorithm audit is required now. Instruction lane
baseline and measurement will be required for the integrated execution path if
it is request-critical or makes a quantitative performance claim.

No runtime dependency was introduced: the Contract types reviewed contain
generic context and validation interfaces, not this component-specific state
graph. Future adapters must use the existing authoritative boundaries. No
exception code is allocated by this slice. ARFA and ASVS levels remain
undeclared per the accepted shared admission ADR. The actual external
owner-controlled security policy is still required.

The original lifecycle slice used the official pinned DevKit 1.12.1. Current
development verification follows the admitted DevKit 1.13.0 pins in CI; the
original recorded evidence is not rewritten. The lock and all configuration thresholds are committed.
The development workflow runs the same official quality, coverage, mutation,
algorithm and documentation checks on both PHP versions. Passing those
checks does not imply complete admission. Independent G2/G3 review and G6
remain outstanding.
