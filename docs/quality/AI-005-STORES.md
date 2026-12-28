# AI-005 database adapter candidate

This internal integration requires an explicitly installed kariricode/database
^5.1.1. It remains optional and development-only pending Database ASVS L2.
Use resources/database/agent.sql on an empty transactional database and a
dedicated autocommit writer. Never use a replica or an ambient transaction.
The host authenticates the tenant before invoking any port.

DatabaseCheckpoints stores a digest of the immutable request and a mutable
state projection. The host must retain the original proposal durably and
supply a resolver scoped by tenant and invocation ID. The digest binds
the correlation, idempotency and attempt IDs, request and exact expiry.
A mismatched or missing original fails recovery. A restored state is never
permission to dispatch. The host must verify observations, reevaluate policy
and use PreDispatchGate before the effect.

The host selects a lease mode when registering each invocation. For externally
managed rows the trusted host supplies increasing positive fences. For database
leases inject DatabaseLease into both DatabaseCheckpoints and DatabaseOutboxClaim.
The worker identity must be unique per process incarnation and authenticated by
the host. Use the same trusted, synchronized, nondecreasing clock in integer
seconds on every worker. Never derive identity, clock or duration from a request.
Use a local clock read only, since it runs under the checkpoint row lock.

A managed row requires the exact worker and fence, including reconciliation.
Renew before expiration using the current record. A renewal must extend the
deadline. At or after expiration call takeOver with the last observed record.
Only Saved confirms acquisition. Reload the new fence before proceeding.
Transfer leaves the revision unchanged and preserves claimed intents. A late
claim keeps its receipt and refuses permission. Recover through reconciliation.
No lease can cancel an already running external effect. Downstream services
still need cooperative fencing. Keep the worker clock healthy and fail closed
on clock faults.

Existing candidate tables need nullable lease_owner CHAR(64) and lease_until
BIGINT columns before deployment. Existing rows with both values NULL retain
external fencing. Use the schema check from agent.sql for fresh deployments.
A Running
transition requires a matching pending intent. The guarded update and intent
insert share one transaction. Unknown cannot be closed by this generic port.
Use DatabaseOutboxClaim with PreDispatchGate and the exact loaded Running
record, its binding and its attempt ID. The claim guards the revision, fence
and request. It commits a receipt and changes pending to claimed before any
external work. Only Authorized permits dispatch. On interruption, classify
the outcome as Unknown. Never requeue a claimed attempt automatically.
Leaving Running retires its outbox row in the checkpoint transaction.

DatabaseCheckpoints::reconcile reads the current unknown checkpoint and
queries a host-supplied ReconciliationAuthority outside the transaction.
The authority must independently verify the evidence and its subject.
Use an opaque, tenant-unique reference of at most 255 characters without
secrets. A subject mismatch, missing authority, inconclusive lookup or
storage failure cannot close Unknown. The final guarded update, outbox
closure and audit row commit together. The audit is an internal projection,
not a reconciliation wire payload. It never changes budget accounting.

For a fresh disposable database apply agent.sql. For a previous development
schema install only the new kc_ai_agent_resolution table from that file.
Quiesce workers and reconcile old pending rows against their checkpoint
and receipts first. Historical intents are never safe to replay by default.

DatabaseReceipts uses disjoint inbox and dispatch namespaces. Use a stable
tenant-scoped attempt key. Only an inserted dispatch receipt grants a claim.
Retain receipts across restarts. A crash after claiming requires independent
reconciliation, never automatic resubmission. Inbox deduplication does not
make an external effect atomic. No outbox relay is included.

## Reproduction

Run php tests/Integration/prove-operational.php sqlite on a Linux development
host with pcntl. For pgsql use the same isolated socket, empty database and
environment as tests/Integration/prove-checkpoint.php with at least 110
available database sessions. Each race starts 100 processes. Use a fresh
database for every run. The dedicated test creates its own tables.

The CI workflow runs the same proof on a disposable MariaDB 10.11 container
on loopback using the image digest pinned by kariricode/database. The test
requires the explicit KC_AGENT_PROOF_MARIA opt-in and an ephemeral password.

Local candidate evidence on PHP 8.4.27 with DevKit 1.14.0 includes SQLite
and PostgreSQL 17.12. The isolated PostgreSQL run used authenticated loopback
instead of the fixture socket. Lease takeover, registration, authorization, outbox, inbox, claim, uncertainty and
resolution each produced one winner and 99 expected losing outcomes. The rollback
tests inject failed outbox, receipt and resolution inserts on SQLite. Local MariaDB, distributed clock skew, external
effects, production recovery and admission remain unverified.
