CREATE TABLE kc_ai_agent_checkpoint (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    replay_key CHAR(64) NOT NULL,
    binding_hash CHAR(64) NOT NULL,
    phase VARCHAR(24) NOT NULL,
    revision BIGINT NOT NULL CHECK (revision >= 0),
    fence BIGINT NOT NULL CHECK (fence > 0),
    lease_owner CHAR(32) NOT NULL,
    lease_until BIGINT,
    PRIMARY KEY (tenant_key, invocation_key),
    UNIQUE (tenant_key, replay_key)
);

CREATE TABLE kc_ai_agent_resolution (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    evidence_ref VARCHAR(255) NOT NULL,
    evidence_key CHAR(64) NOT NULL,
    resolved_phase VARCHAR(24) NOT NULL,
    PRIMARY KEY (tenant_key, invocation_key),
    UNIQUE (tenant_key, evidence_key),
    FOREIGN KEY (tenant_key, invocation_key) REFERENCES kc_ai_agent_checkpoint (tenant_key, invocation_key)
);
