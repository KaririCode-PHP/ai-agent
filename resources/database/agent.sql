CREATE TABLE kc_ai_agent_checkpoint (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    replay_key CHAR(64) NOT NULL,
    binding_hash CHAR(64) NOT NULL,
    phase VARCHAR(24) NOT NULL,
    revision BIGINT NOT NULL CHECK (revision >= 0),
    fence BIGINT NOT NULL CHECK (fence > 0),
    lease_owner CHAR(64),
    lease_until BIGINT,
    CHECK ((lease_owner IS NULL AND lease_until IS NULL) OR (lease_owner IS NOT NULL AND lease_until IS NOT NULL AND lease_until > 0)),
    PRIMARY KEY (tenant_key, invocation_key),
    UNIQUE (tenant_key, replay_key)
);

CREATE TABLE kc_ai_agent_outbox (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    dispatch_revision BIGINT NOT NULL,
    fence BIGINT NOT NULL,
    status VARCHAR(16) NOT NULL,
    PRIMARY KEY (tenant_key, invocation_key, dispatch_revision),
    FOREIGN KEY (tenant_key, invocation_key) REFERENCES kc_ai_agent_checkpoint (tenant_key, invocation_key)
);

CREATE TABLE kc_ai_agent_receipt (
    tenant_key CHAR(64) NOT NULL,
    channel VARCHAR(16) NOT NULL,
    message_key CHAR(64) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    PRIMARY KEY (tenant_key, channel, message_key)
);

CREATE TABLE kc_ai_agent_resolution (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    evidence_ref VARCHAR(255) NOT NULL,
    evidence_key CHAR(64) NOT NULL,
    resolved_phase VARCHAR(24) NOT NULL,
    revision BIGINT NOT NULL,
    fence BIGINT NOT NULL,
    PRIMARY KEY (tenant_key, invocation_key),
    UNIQUE (tenant_key, evidence_key),
    FOREIGN KEY (tenant_key, invocation_key) REFERENCES kc_ai_agent_checkpoint (tenant_key, invocation_key)
);
