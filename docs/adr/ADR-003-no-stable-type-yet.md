# ADR-003: Promise no stable type in 0.1

- Status: Proposed. The maintainer confirms it with the first release
- Date: 2026-12-29

## Context

A version number promises nothing until each type says whether it belongs to the public API (Specification, section
32.3). A stable type cannot change before the next major version. What this library calls an effect, a policy and
evidence has been tried with one invoice and one simulated provider, and with no application in production.

## Decision

1. **Every type that an application builds, implements, receives or catches is `@experimental`**, and so are the two
   tables in `resources/database/`. A minor version may change them, and the changelog says how to upgrade.
2. **Everything else is `@internal`** and can change in any version.
3. **No type is `@api` yet.** These questions have to be settled first:

   | What | Why it can still change |
   |---|---|
   | The moment at which the policy is asked for the first time | Today the request is stored before it. A person without the right can use up a key that way |
   | `CheckpointStore` | Only one implementation exists, and it is the one for databases |
   | `InvocationState` | The approval of a second person (KC-AI-011-R04) and an outbox (R08) may need a state or a column more |
   | `ReconciliationAuthority` | No remote provider has answered it yet |

`ApiSurfaceTest` compares the mark of each type with this rule.

## Consequences

- `composer require` writes `^0.1.0`, which takes no 0.2.0. An application moves to it when it has read the changelog.
- The numbers of `AgentCode` keep their meaning in every version. A number is not used again.
- The texts of exceptions and the speed are no part of any promise.
- A type becomes stable in a decision of its own.

## Alternatives Considered

- **Mark `InvocationExecutor` and its values as stable.** Rejected: the first question above would then need a new major
  version.
- **Say it in the README alone.** Rejected: static analysis reads the mark at the type, and a reader of the code does too.

## References

- KaririCode Specification 4.11.1, section 32.3.
- [ADR-002](ADR-002-one-attempt-per-invocation.md): the states and the two tables.
