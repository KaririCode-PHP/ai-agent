# Changelog

All notable changes are recorded here. This project uses Semantic Versioning
for released APIs and Conventional Commits.

## [Unreleased]
- Adopt published Serializer 5.0.0 and its strict Exception 3.0.1 dependency.

- Document the optional Database dependency for operational adapters in
  Composer suggestions and the installation requirements.

- Add optional database worker leases with bounded renewal, fenced takeover, atomic outbox ownership transfer and an expiry check after dispatch receipt commit.

- Recheck authenticated context and expiry after policy lookup and durable dispatch claim. Preserve a consumed claim on final refusal and fail closed on clock errors.

- Claim pending dispatches through the policy gate and retire outbox intents with their checkpoints. Resolve unknown attempts only with independent evidence and an atomic audit row.

- Add optional database checkpoint, atomic outbox, inbox and single-use dispatch adapters with guarded revisions, worker fencing and a 100-process development race.

- Refresh the development lock to signed Serializer 4.0.1 without changing the internal Agent API or admission status.

- Exercise expiry on initial delivery and replay, reject duplicate effect evidence and document the UTF-8 byte prefilter mutation.

- Read the host clock on every authorization and dispatch binding check, including reused rechecks.

- Adopt the published, signed and attested DevKit 1.13.0 and target Specification 4.10.0 without raising the package verification or admission declarations.

- Bind synthetic resolver evidence to its tenant and test colliding dispatch identifiers.
- Verify legitimate independent reconciliation and bidirectional proof rejection for colliding tenant records, including receipt isolation.

- Verify the signed DevKit tag and build provenance with a SHA-256-pinned independent CLI before development gates.

### Added

- Clarify the unreleased internal Agent scope, locked development install
  and deterministic immutable-value preview in the README. No public runtime
  capability or admission is claimed.

- Extend the development-only Database proof with atomic dispatch-intent enqueue, a cooperative inbox and local counter, exact replay, unknown-state refusal and process-death boundaries. No production outbox or external dispatch capability is introduced.

- Add a development-only Database proof of durable tenant-scoped key uniqueness, strict compare-and-swap, process-death recovery and cross-tenant denial. No production persistence adapter is released.

- Capture the authenticated request binding with the published Contract and Serializer, require a fresh matching binding for sensitive checkpoint transitions, and prepare immutable revision-checked candidates without claiming durable CAS or dispatch.

- Implement the internal A1 invocation lifecycle policy, with exhaustive state/observation tests and a wire-state conformance test. No authorization, persistence or dispatch is implied.
- Establish pinned DevKit root configuration and runtime development CI.

- Run the synthetic reconciliation oracle in CI under normal and optimized Python.

- Bind synthetic reconciliation receipts to state updates and verify rollback and replay after reopening SQLite.

- Exercise fenced tool reconciliation, reservation retention and competing resolutions in a SQLite test oracle.

- Establish the English v0.3.0 draft specifications, acceptance oracles and
  component ownership before runtime implementation.
- Document the applicable KaririCode Specification and evidence requirements.
- Accept ADR-001: waiting for an approval or a reconciliation is derived from the
  records, never stored as a state.

### Changed

- Adopt the signed, admitted DevKit 1.14.0 and its first-party E-099
  cognitive complexity checks without weakening the existing thresholds.
  Remove the abandoned cognitive complexity tool from the engineering lock.

- Move `docs/specifications/` to `docs/spec/`, the folder that KaririCode
  Specification §17.2 gives to specifications.

- Pin the draft CI to the verified DevKit 1.12.1 release.

### Fixed

- Composer requires `ext-mbstring`: the check of invocation text calls it, so an installation without
  it failed at run time.
- Reject malformed Unicode scalar values in draft JSON fixtures before schema
  validation, including keys and nested strings. Preserve valid supplementary
  Unicode characters. No production parser or wire schema changes.

- Reject non-exact SHA-256 request and argument digests in the draft invocation
  schema, including a trailing linefeed accepted by some regex engines.

- Preserve exact numeric values in the draft invocation/reconciliation oracle;
  reject fractional fences, revisions and non-finite numeric input before acceptance.

No runtime API, public package or formal conformity level is released.
