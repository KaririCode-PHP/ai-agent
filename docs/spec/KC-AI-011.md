# KC-AI-011 — Agent Orchestration

Status: proposed normative draft v0.3.0 | Owner: `ai-agent` | Priority: P1

## Scope and baseline

Runtime context, Queue, Processor Pipeline and Authorization. The baseline is
structural or documentary evidence, not runtime certification. The proposed
component is optional and does not own model inference, MCP transport, or
knowledge retrieval.

## Normative requirements

- **KC-AI-011-R01** The implementation MUST enforce a bounded state machine.
- **KC-AI-011-R02** The implementation MUST separate model proposal from tool execution.
- **KC-AI-011-R03** The implementation MUST persist checkpoints.
- **KC-AI-011-R04** The implementation MUST require approval for policy-defined effects.
- **KC-AI-011-R05** The implementation MUST reconcile uncertain outcomes.
- **KC-AI-011-R06** The implementation MUST bind the authenticated actor,
  tenant, action, resource, tool, canonical argument digest, and expiry to the
  authorization decision and recheck the binding before executing an effect.
- **KC-AI-011-R07** The implementation MUST durably bind the idempotency key to
  the canonical request before an external effect, deny mismatched reuse, and
  use compare-and-swap revision and cooperative fencing where applicable.
- **KC-AI-011-R08** The implementation MUST not release or settle an uncertain
  budget reservation solely on timeout, local cancellation, or a model claim.
  Unknown charges retain their reserved ceiling until reconciled by the budget
  ledger.
- **KC-AI-011-R09** The implementation MUST validate the invocation and
  reconciliation wire contracts without coercion and require verified evidence
  before accepting a conclusive outcome.
- **KC-AI-011-R10** The implementation MUST verify the scope and provenance of
  every external observation; proposed tool arguments and external content
  cannot change identity, tenant, scope or approval.

## Threat model

Infinite loops, duplicate effects, crash after external commit, stale workers,
replay, scope escalation, compromised external content, dishonest or incomplete
provider accounting and cross-tenant reconciliation. Treat model output and
retrieved content as untrusted. A valid JSON record, a hash, or a valid signature
alone does not prove that the authorized effect occurred.

## Acceptance

State transition coverage; crash recovery; concurrent budget and replay tests;
revocation races; same-key/different-request rejection; tenant-binding checks;
stale cooperative fencing; absence and success reconciliation with independent
evidence. Every requirement MUST have a traceable test or an explicit independent
review record. See the [lifecycle](../architecture/INVOCATION_LIFECYCLE.md).

## Admission

Apply KaririCode Specification 4.10.0 and ARFA 1.3 at the substantiated
conformance level. Verify applicable official DevKit gates without weakening
them, including mandatory security controls. Test PHP 8.4 and 8.5. Record
commit SHA, tool versions, test results, limitations and artifact digests.
Missing mandatory evidence prevents release and any declaration of
conformance.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
| --- | --- | --- |
| KC-AI-011-R01 | KC-AI-011-T01 | Illegal transitions rejected; terminal states absorbing |
| KC-AI-011-R02 | KC-AI-011-T02 | Model proposal cannot directly call handler |
| KC-AI-011-R03 | KC-AI-011-T03 | Crash after checkpoint resumes with same invocation ID |
| KC-AI-011-R04 | KC-AI-011-T04 | Missing approval prevents effect |
| KC-AI-011-R05 | KC-AI-011-T05 | Unknown outcome enters reconciliation, never blind retry |
| KC-AI-011-R06 | KC-AI-011-T06 | Missing, expired or changed authorization binding prevents effect |
| KC-AI-011-R07 | KC-AI-011-T07 | Same-key/different-request fails; stale writer cannot commit |
| KC-AI-011-R08 | KC-AI-011-T08 | Unknown charge retains budget ceiling; authoritative settlement is idempotent |
| KC-AI-011-R09 | KC-AI-011-T09 | Invalid shape, semantic or provenance claims cannot advance state |
| KC-AI-011-R10 | KC-AI-011-T10 | Cross-tenant evidence and untrusted scope changes are rejected |

All runtime tests MUST run against a pinned candidate revision. Missing evidence
is NOT_RUN and blocks admission. Synthetic fixtures contain no production secrets.
