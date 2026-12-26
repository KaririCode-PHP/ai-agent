-- Disposable cooperative inbox development proof only.
CREATE TABLE kc_ai_inbox_proof (
    tenant_id TEXT NOT NULL,
    invocation_id TEXT NOT NULL,
    attempt_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    dispatch_revision BIGINT NOT NULL,
    PRIMARY KEY (tenant_id, attempt_id),
    FOREIGN KEY (tenant_id, attempt_id) REFERENCES kc_ai_outbox_proof (tenant_id, attempt_id)
);
