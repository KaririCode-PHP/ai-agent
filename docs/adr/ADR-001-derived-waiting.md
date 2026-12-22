# ADR-001: Derive waiting from the records of a run

- Status: Accepted
- Date: 2026-12-22

## Context

A run can stop for days, until somebody approves an effect or an uncertain outcome
is reconciled. A state such as `waiting_approval` or `reconciling` looks like the
natural way to store that.

`invocation.json` has nine states and neither of those two, because other records
already hold the facts:

- An approval has its own record, bound to the canonical argument digest
  (KC-AI-008-R04). It can be granted, refused, revoked or expire while the run does
  nothing.
- An uncertain outcome is the state `unknown` of the invocation, which only a
  conclusive reconciliation ends.

A stored "waiting" repeats those facts. After a crash, or when an approval expires,
the copy and the records can disagree, and something has to choose between them just
before an effect.

## Decision

Waiting is computed. It is never stored as a state of a run or of an invocation.

| The run waits for | It is computed from |
| --- | --- |
| An approval | An invocation in `proposed` or `authorized` whose required approval is undecided and has not expired |
| A reconciliation | An invocation in `unknown` |

Just before an effect, the runtime reads the records and not the computed value. A
screen or a metric can show that value, and no input can set it.

## Consequences

- `invocation.json` keeps its nine states.
- An approval that expires or is revoked needs no write to the run.
- The approval record has no schema yet. Slice A4 defines it before any behavior:
  today this repository has only `invocation.json` and `reconciliation.json`.
- An escalation (`still_unknown_escalated`) leaves the invocation in `unknown`, so the
  run still waits.
- Listing every waiting run is a query over the records. A projection can serve it if
  it can be rebuilt from them.

## Alternatives Considered

- **States `waiting_approval` and `reconciling` in `invocation.json`.** Rejected: each one
  adds transitions and a second source for the same fact.
- **A `waiting_for` field in the checkpoint.** Rejected: the run saves the checkpoint, and
  an approval changes without the run.
- **A queue message as the only trace of the wait.** Rejected: a lost message would hide
  it. A message can wake the run, which then reads the records.

## References

- [Invocation lifecycle](../architecture/INVOCATION_LIFECYCLE.md) and
  [KC-AI-011](../specifications/KC-AI-011.md), requirements R01, R03, R04 and R05.
- [KC-AI-008](https://github.com/KaririCode-PHP/ai-platform/blob/5703b1782d12db830e6006c244a1b0e44474029f/docs/specifications/KC-AI-008.md),
  requirement R04.
- [`invocation.json`](../../schemas/invocation.json) and
  [`reconciliation.json`](../../schemas/reconciliation.json).
- [Conformance blueprint](https://github.com/KaririCode-PHP/ai-platform/blob/5703b1782d12db830e6006c244a1b0e44474029f/docs/how-to/conformance-blueprint.md),
  decision D-08, slices A3 and A4.
