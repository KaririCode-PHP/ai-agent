-- The invocations of kariricode/ai-agent, for SQLite, PostgreSQL, MySQL and MariaDB.
-- MySQL and MariaDB need a database with the character set utf8mb4.
--
-- tenant_key, invocation_key, replay_key, attempt_key and reference_key are the SHA-256 of tenant_id, invocation_id,
-- idempotency_key, attempt_id and reference. The library looks for them alone, because databases differ in how they
-- compare text.
--
-- A time is the number of microseconds since 1970 in UTC. A row has the time of each state that it reached, and until
-- its end the time when the lease of its worker ends. fence is 1 for the worker that stored the request, and each worker
-- that takes the invocation over raises it by one.
--
-- docs/adr/ADR-002-one-attempt-per-invocation.md says how long to keep a row and how to delete it.

CREATE TABLE kc_ai_agent_checkpoint (
    tenant_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    replay_key CHAR(64) NOT NULL,
    attempt_key CHAR(64) NOT NULL,
    binding_hash CHAR(64) NOT NULL,
    tenant_id VARCHAR(128) NOT NULL,
    invocation_id VARCHAR(128) NOT NULL,
    correlation_id VARCHAR(128) NOT NULL,
    idempotency_key VARCHAR(255) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    actor_id VARCHAR(128) NOT NULL,
    target_action VARCHAR(128) NOT NULL,
    target_resource VARCHAR(512) NOT NULL,
    target_tool VARCHAR(128) NOT NULL,
    arguments_digest CHAR(64) NOT NULL,
    expires_at BIGINT NOT NULL,
    phase VARCHAR(24) NOT NULL,
    revision BIGINT NOT NULL CHECK (revision >= 0 AND revision < 9223372036854775807),
    fence BIGINT NOT NULL CHECK (fence > 0),
    reference VARCHAR(255),
    reference_key CHAR(64),
    lease_owner CHAR(32) NOT NULL,
    lease_until BIGINT,
    proposed_at BIGINT NOT NULL,
    authorized_at BIGINT,
    running_at BIGINT,
    unknown_at BIGINT,
    ended_at BIGINT,
    PRIMARY KEY (tenant_key, invocation_key),
    UNIQUE (tenant_key, replay_key),
    UNIQUE (tenant_key, attempt_key),
    CHECK ((lease_until IS NULL) <> (ended_at IS NULL))
);

CREATE INDEX kc_ai_agent_checkpoint_reference ON kc_ai_agent_checkpoint (tenant_key, reference_key);

-- Recovery looks for the invocation whose lease ended first, and passes over those that wait for a person.
CREATE INDEX kc_ai_agent_checkpoint_lease ON kc_ai_agent_checkpoint (lease_until, fence);

-- What the references said about an invocation whose outcome was unknown, also what contradicts its end. The times are
-- those when a reference said for the first time that the effect happened, and that it did not.
CREATE TABLE kc_ai_agent_evidence (
    tenant_key CHAR(64) NOT NULL,
    reference_key CHAR(64) NOT NULL,
    invocation_key CHAR(64) NOT NULL,
    reference VARCHAR(255) NOT NULL,
    success_seen_at BIGINT,
    absence_seen_at BIGINT,
    PRIMARY KEY (tenant_key, reference_key),
    FOREIGN KEY (tenant_key, invocation_key) REFERENCES kc_ai_agent_checkpoint (tenant_key, invocation_key)
);

-- Whoever deletes an invocation makes the database look for its evidence.
CREATE INDEX kc_ai_agent_evidence_invocation ON kc_ai_agent_evidence (tenant_key, invocation_key);
