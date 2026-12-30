# A1 durable checkpoint persistence development proof

Status: development only. This is not a production mapper, execution boundary
or release admission.

KC-AI-011-R03 and R07 require durable checkpoints, tenant-scoped unique
idempotency keys and atomic revision compare-and-swap. The existing
[A1 binding and checkpoint candidate](A1-BINDING-CHECKPOINT.md) generates an
immutable local proposal and explicitly cannot choose the winner of a race.
The new disposable fixture verifies storage primitives against the existing
KaririCode Database 5.1.1 Connection contract, not a replacement database
layer. Database is a locked **development dependency** only.

## Why this is a proof, not a production adapter

The published Database 5.1.1 declaration targets ASVS level 1; the current
KaririCode security specification requires level 2 for Database. Full
admission of its updated candidate remains an external prerequisite. This
proof therefore lives under tests, outside the runtime classmap, and takes
only disposable synthetic inputs. The DDL is a test fixture, not a
production migration.

Specification §9.2 reserves reconstitution to a persistence-layer hydrator.
This proof neither duplicates ORM hydration nor restores a domain checkpoint
from a row. Independent workers derive snapshots from their known synthetic
inputs and the fixture checks durable row values. Real crash recovery of an
agent runtime will require a reviewed mapper, full wire-contract storage,
trusted authorization policy, budget evidence, cooperative fencing where
applicable, and integrated outbox/dispatch lifecycle. The tests do not certify
these facilities or ASVS/ARFA admission.

## Control and storage design

The proof reuses authenticated identity from the synthetic Contract context and
requires its matching tenant/actor binding before touching the database.
Expired or missing context and outer transactions deny. Replayed requests
never authorize effects or return protected material. The caller's observation
in tests is a known synthetic fact, not an external proof-verification API.

Every field of the initial immutable identity projection, digest, expiry,
state and revision is bound as a SQL parameter. The SQLite/PostgreSQL DDL
has a composite primary key on tenant and invocation and a unique key on
tenant and idempotency key. An INSERT ON CONFLICT DO NOTHING followed by an
exact field comparison inside the same transaction distinguishes one insert,
identical intent replay and conflicting reuse. A separate connection confirms
the committed state. The conditional UPDATE matches the tenant, every stable
identity and request field, original state and original revision and sets
the new state and revision from the internal lifecycle policy. Exactly one
affected row yields a save only after the outermost transaction returns.
Unexpected results, faults or uncertain storage return a non-permissive
Unconfirmed proof outcome; no effect can be dispatched.

These SQL statements target SQLite and PostgreSQL with the proof's binary
or deterministic C collation; other engines and tenant-wide authorization
policies are not homologated here.

## Executable evidence

The DevKit integration suite exercises isolated SQLite, including stale
revision, different tenant and actor, expiry, key conflict, absorption of
terminal states, unknown-state retry rejection, nested transaction refusal,
abort rollback and corrupted stored immutable identity.

A complementary PHP proof starts four and sixteen independent processes
for each of the same-intent insert, conflicting insert and competing CAS
lanes. Each child uses a fresh actual Database connection, waits on a file
barrier, and records exactly one outcome. A separate parent connection
verifies the single committed row/revision. Two further cases terminate a
worker with SIGKILL after the confirmed insert, or during a real uncommitted
DBAL transaction; reopening confirms a replay or no committed mutation
respectively. Child barriers and waits have finite deadlines.

Use a disposable proof database only:

```bash
php tests/Integration/prove-checkpoint.php sqlite
```

The proof entry point also runs the subsequent [A2 cooperative outbox proof](A2-OUTBOX-PROOF.md). The development CI provisions a fresh isolated local PostgreSQL server,
using a unique UNIX socket directory, disabled TCP listening and a dedicated
database named `agent_checkpoint_proof`. With that disposable server only,
the proof accepts `KC_AGENT_PROOF_PG=1` and its local PGHOST/USER values:

```bash
KC_AGENT_PROOF_PG=1 php tests/Integration/prove-checkpoint.php pgsql
```

This is a real database storage proof, not an external-effect exactly-once
claim, not proof that a model may authorize itself, and not a production
checkpoint recovery or admission verdict.
