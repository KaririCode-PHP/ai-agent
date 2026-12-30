-- A synthetic local database counter, never a real external effect.
CREATE TABLE kc_ai_effect_proof (
    tenant_id TEXT NOT NULL,
    attempt_id TEXT NOT NULL,
    effect_count BIGINT NOT NULL CHECK (effect_count >= 1),
    PRIMARY KEY (tenant_id, attempt_id),
    FOREIGN KEY (tenant_id, attempt_id) REFERENCES kc_ai_inbox_proof (tenant_id, attempt_id)
);
