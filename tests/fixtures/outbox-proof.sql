-- Disposable cooperative outbox development proof only.
CREATE TABLE kc_ai_outbox_proof (
    tenant_id TEXT NOT NULL,
    invocation_id TEXT NOT NULL,
    attempt_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    dispatch_revision BIGINT NOT NULL CHECK (dispatch_revision >= 1),
    status TEXT NOT NULL CHECK (status IN ('pending', 'acknowledged')),
    PRIMARY KEY (tenant_id, attempt_id),
    UNIQUE (tenant_id, invocation_id),
    FOREIGN KEY (tenant_id, invocation_id) REFERENCES kc_ai_checkpoint_proof (tenant_id, invocation_id)
);
