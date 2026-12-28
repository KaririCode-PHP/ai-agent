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

A trusted lease authority supplies positive fence tokens. The same holder may
advance more than once. An accepted higher token fences older writes. This
store does not issue leases or detect expiration before takeover. A Running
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

Local candidate evidence on PHP 8.4.27 with DevKit 1.14.0 includes SQLite
and PostgreSQL 17.12. The isolated PostgreSQL run used authenticated loopback
instead of the fixture socket. Registration, authorization, outbox, inbox, claim, uncertainty and
resolution each produced one winner and 99 expected losing outcomes. The rollback
tests inject failed outbox, receipt and resolution inserts on SQLite. MariaDB, lease expiry, external
effects, production recovery and admission remain unverified.
