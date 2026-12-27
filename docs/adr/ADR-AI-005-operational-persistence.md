# ADR: AI-005 Operational Persistence and Recovery Ports

- **Status:** Candidate (ports and invariants committed; live PostgreSQL/MariaDB adapters and 100-worker concurrency proofs remain open)
- **Date:** 2026-12-27
- **Issue:** AI-005

## Context

The existing database classes under `tests/Support/Checkpoint/` (`DatabaseCheckpointProofStore`, `DatabaseOutboxProofStore`) are explicitly marked as development-only proof infrastructure:

- Hardcoded to SQLite/PostgreSQL `ON CONFLICT DO NOTHING`.
- Bound to disposable `*_proof` table names.
- Missing monotonic worker fencing tokens for lease expiration and stale-worker protection.
- Bound to `kariricode/database`, which is currently in `require-dev` rather than `require`.

## Decision

1. Define operational persistence ports inside `KaririCode\AI\Agent\Persistence\` with zero database coupling:
   - `CheckpointStore` (tenant-scoped register, CAS + fencing token transition with atomic optional `OutboxRecord`, durable reload).
   - `CheckpointRecord` (immutable `InvocationCheckpoint` + monotonic `fenceToken`).
   - `OutboxRecord` (durable dispatch intent tied to `dispatchRevision`).
   - `InboxStore` (tenant-scoped inbound message deduplication).
   - `ReconciliationRecord` (requires `ReconciledSuccess` or `ReconciledAbsence` plus non-empty `evidence` per blueprint `C-08`).
   - `PersistenceOutcome`.
2. Operational adapters live behind these ports and MUST satisfy:
   - No database transaction open across external tool/LLM calls.
   - Checkpoint transition and outbox insert persisted atomically in one transaction.
   - Stale `fenceToken` or mismatched `expectedRevision` rejected with `PersistenceOutcome::Conflict`.
   - `Unknown` executions never silently downgraded to `Failed` without explicit reconciliation evidence.
   - Strict tenant scoping on every query and mutation.

## Open Gates Before Production Admission

- `kariricode/database` ASVS Level 2 admission.
- Concrete PostgreSQL and MariaDB adapters implementing `CheckpointStore` and `InboxStore`.
- 100-worker concurrent race tests, crash-before/after-dispatch tests, lease expiration tests, and revocation-during-recovery tests.
