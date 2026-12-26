# Repository guidance

This repository is in specification-first development. Read the README, the
component specification and the applicable decisions before implementation.

- Follow [KaririCode Specification 4.10.0](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e)
  and ARFA 1.3 as the current normative authority. The package retains its
  previously verified Specification 4.9.0 declaration until applicable
  conformance evidence is complete. Use PHP 8.4+ and validate PHP 8.4 and 8.5.
- Reuse official KaririCode Contract for shared abstractions. No new runtime
  dependencies or cross-component coupling without justified review.
- Follow the official exception families: one final class per failure, private
  constructor, fixed code/text, public static named constructors, typed
  readonly failure data. Expected validation and authorization outcomes are
  domain Results, not exceptions.
- Keep Configuration defaults and schemas single-source (§31.1), refuse
  explicitly invalid settings, and never provide a default secret.
- Use semantic directories, one type per file, strict types, named arguments
  for three or more parameters, and documented API tiers. Do not introduce an
  implementation just to satisfy a draft diagram.
- Run applicable quality and security gates locally before any push; use
  DevKit with a pinned and verified toolchain. Keep gate thresholds intact.
- Record evidence, scope, revision, limitations and the precise status of each
  test. Never claim conformity on a schema fixture alone.
- Use Conventional Commits, English source/docs, and update the CHANGELOG.
  CI is a second validation; only release an admitted exact revision, with
  signed tags, artifact provenance, SBOM and maintainer approval.

See the [admission plan](docs/quality/ADMISSION.md). Do not declare a level
before approval.
