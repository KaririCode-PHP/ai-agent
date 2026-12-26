-- Disposable SQLite/PostgreSQL development proof only; not a production migration.
CREATE TABLE kc_ai_checkpoint_proof (
    tenant_id TEXT NOT NULL,
    invocation_id TEXT NOT NULL,
    correlation_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    attempt_id TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    action TEXT NOT NULL,
    resource TEXT NOT NULL,
    tool TEXT NOT NULL,
    arguments_digest TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    state TEXT NOT NULL CHECK (state IN ('proposed', 'authorized', 'running', 'succeeded', 'failed', 'denied', 'cancelled_local', 'cancelled_remote', 'unknown')),
    revision BIGINT NOT NULL CHECK (revision >= 0),
    PRIMARY KEY (tenant_id, invocation_id),
    UNIQUE (tenant_id, idempotency_key)
);
