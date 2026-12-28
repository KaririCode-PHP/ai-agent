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
A separate evidence-backed reconciliation writer remains pending.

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
instead of the fixture socket. Registration, authorization, outbox, inbox and
claim each produced one winner and 99 expected losing outcomes. The rollback
test injects a failed outbox insert on SQLite. MariaDB, lease expiry, external
effects, production recovery and admission remain unverified.
