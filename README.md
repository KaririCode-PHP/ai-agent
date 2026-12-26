# KaririCode AI Agent

[![CI](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Status](https://img.shields.io/badge/status-specification%20draft-orange)](#limits)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20target-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20target-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.10.0%20target-blue)](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e)

Bounded agent orchestration, authorization binding, durable checkpoints and reconciliation of uncertain external effects.

**Specification draft v0.3.0; partial runtime development.** Intended namespace: `KaririCode\AI\Agent`. No PHP API or Composer package has been released.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

The proposed component defines the following capabilities:

- Explicit invocation lifecycle with absorbing terminal states and a nonterminal unknown state.
- Separation of model proposals, authorized decisions and executed effects.
- Persistent idempotency keys, canonical request digests, revisions and cooperative fencing.
- Independent reconciliation evidence; no blind retries or inferred cancellation.

## Requirements

- PHP ^8.4 for the internal lifecycle, binding and checkpoint policy and local DevKit checks.
- [KaririCode Specification 4.10.0](https://github.com/KaririCode-PHP/specification/tree/2e04f0f1a913da6c5cb54253953eaa80fae3eb3e), ARFA 1.3 and OWASP ASVS 5.0 as prospective admission standards.
- [KaririCode Contract](https://github.com/KaririCode-PHP/contract) for trusted context and identity.
- [KaririCode Serializer](https://github.com/KaririCode-PHP/serializer) for RFC 8785 canonical JSON.
- Python 3.10+ for specification fixtures only; no production dependency is introduced.

## Installation

This repository holds design artifacts and internal lifecycle, binding and checkpoint preparation code. It is not published on Packagist. To examine the development candidate:

```bash
git clone https://github.com/KaririCode-PHP/ai-agent.git
cd ai-agent
```

While the initial proposal is under review, check out its pull request branch
to access the draft files. The Composer manifest exports the component namespace for development. The lifecycle and checkpoint types are internal and not an admitted public API.

## Usage

Validate the [invocation](schemas/invocation.json) and [reconciliation](schemas/reconciliation.json) contract fixtures. A timeout after dispatch enters unknown; a confirmed-absent or confirmed-succeeded reconciliation requires independent evidence. The schema oracle checks record shape and digest linkage, not external effects. The development-only Database proof additionally exercises tenant-scoped key uniqueness and compare-and-swap on disposable databases and a synthetic cooperative outbox/inbox transaction; see [A1 persistence proof](docs/quality/A1-PERSISTENCE-PROOF.md) and [A2 outbox proof](docs/quality/A2-OUTBOX-PROOF.md).

```bash
python3 -m venv .venv
source .venv/bin/activate
python3 -m pip install -r tests/requirements.txt
python3 tests/validate_schemas.py
```

These commands exercise synthetic development fixtures without a provider account
or production credentials.

## Limits

A partial internal runtime classifies the next invocation state from established facts, captures a context-bound request and prepares immutable checkpoint changes. It has no effect handler, queue worker, persistent state store, policy verifier, evidence verifier or tool executor. A state query is not an execution permit. Runtime authorization, concurrency and external effects are not proven. This is not a certified implementation.

## Architecture

Model proposal → trusted authorization and budget reservation → durable invocation → tool execution → terminal state or reconciliation. Depend on approved ports rather than concrete providers.

Existing ecosystem contracts are reused before new abstractions are proposed.
Expected validation and authorization failures are domain Results; exceptional
failures follow the official Contract exception families. No model-generated
content grants permission, and no configuration secret has a default.

## Ecosystem

- [KaririCode AI Platform](https://github.com/KaririCode-PHP/ai-platform)
- [KaririCode MCP](https://github.com/KaririCode-PHP/mcp)
- [KaririCode AI Knowledge](https://github.com/KaririCode-PHP/ai-knowledge)
- [KaririCode Framework](https://github.com/KaririCode-PHP/framework)
- [KaririCode DevKit](https://github.com/KaririCode-PHP/devkit)

The four AI components are optional. Framework and Contract do not take
mandatory dependencies on them.

## Conformance

| Standard | Status |
| --- | --- |
| Specification 4.10.0 | Normative target; package verification declaration stays at 4.9.0 pending full admission evidence |
| ARFA 1.3 | No level declared |
| ASVS 5.0 | No level declared |
| Draft fixture checks | See [local verification](docs/quality/DRAFT-VALIDATION.md) |
| Runtime quality, security and performance | Development only; full admission NOT_RUN |

See the [admission plan](docs/quality/ADMISSION.md). Documentation and schema
validation are not runtime certification.

## Compatibility

Draft schemas may change before the first approved release. No public PHP API,
wire-format compatibility promise or release tag exists. Future compatibility
is governed by Semantic Versioning and Specification §32.

## Development

Use the verified official DevKit and Composer, then run the same draft checks
locally before pushing:

```bash
composer validate --strict
composer audit --locked --abandoned=fail
kcode --no-docker docs:lint
kcode --no-docker secret:scan
python3 tests/validate_schemas.py
```

The [CI workflow](.github/workflows/ci.yml) verifies these draft checks on PHP
8.4 and 8.5 and executes the internal lifecycle quality checks. Full runtime admission still requires independent evidence and the owner-controlled security policy. See [A1 lifecycle policy](docs/quality/A1-LIFECYCLE-POLICY.md).

## Documentation

- [KC-AI-011 — Agent orchestration](docs/spec/KC-AI-011.md)
- [Invocation lifecycle](docs/architecture/INVOCATION_LIFECYCLE.md)
- [ADR-001 — Derived waiting](docs/adr/ADR-001-derived-waiting.md)
- [Negative cases](tests/negative-cases.md)
- [Traceability](tests/traceability.csv)
- [Portfolio index](https://github.com/KaririCode-PHP/ai-platform/blob/main/docs/architecture/PORTFOLIO.md)
- [A1 lifecycle policy](docs/quality/A1-LIFECYCLE-POLICY.md)
- [A1 binding and checkpoint candidate](docs/quality/A1-BINDING-CHECKPOINT.md)
- [A1 persistence proof](docs/quality/A1-PERSISTENCE-PROOF.md)
- [A2 outbox proof](docs/quality/A2-OUTBOX-PROOF.md)
- [Admission plan](docs/quality/ADMISSION.md)
- [Local draft validation](docs/quality/DRAFT-VALIDATION.md)

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).
No runtime ASVS claim is made.

## Contributing

Follow [AGENTS.md](AGENTS.md), the KaririCode Specification and Conventional
Commits. Open a focused pull request with evidence; do not bypass gates or
claim results that were not executed.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](LICENSE).
