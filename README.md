# KaririCode AI Agent

Proposed specification for bounded, authorized agent orchestration in the
KaririCode ecosystem.

| Package | Namespace | Status |
| --- | --- | --- |
| `kariricode/ai-agent` | `KaririCode\AI\Agent` | Specification draft 0.3.0 |

The objective is to coordinate model requests, tool invocations, durable
checkpoints and uncertain-outcome reconciliation without allowing model output
to authorize effects. This repository does not yet contain a PHP implementation
or a published Composer package.

## Specifications

- [KC-AI-011 — Agent Orchestration](docs/specifications/KC-AI-011.md)
- [Invocation lifecycle and reconciliation](docs/architecture/INVOCATION_LIFECYCLE.md)
- [Invocation schema](schemas/invocation.json)
- [Reconciliation schema](schemas/reconciliation.json)
- [Counterexamples and acceptance tests](tests/negative-cases.md)
- [Requirement traceability](tests/traceability.csv)

Model inference, provider usage and budget contracts belong to
[`kariricode/ai-platform`](https://github.com/KaririCode-PHP/ai-platform).
MCP transport belongs to [`kariricode/mcp`](https://github.com/KaririCode-PHP/mcp).
Source evidence and citation contracts belong to
[`kariricode/ai-knowledge`](https://github.com/KaririCode-PHP/ai-knowledge).
The proposed orchestration layer uses only the boundaries it needs and cannot
introduce reverse dependencies into Framework or Contract.

## Validate the specification artifacts

The checks below use Python solely as a development-time JSON Schema Draft
2020-12 reference oracle; the planned implementation remains PHP 8.4+.
The verifier requires an existing Python environment with `jsonschema` and
its RFC 3339 date-time format checker. It exits unsuccessfully if the dependency
or checker is unavailable; no validation is silently skipped. The reference
validation environment uses jsonschema 4.26.0 with rfc3339-validator 0.1.4
and its six 1.17.0 dependency. These are not PHP package dependencies.

```sh
python3 -m pip install -r tests/requirements.txt
python3 tests/validate_schemas.py
```

This checks schema definitions, synthetic examples and structural
counterexamples. It does not establish runtime authorization, idempotency,
tenant isolation, provider behavior, KaririCode Specification conformance,
ARFA or ASVS conformance. These remain acceptance requirements and require
real implementation and independently reviewed evidence before release.

## Development and admission

Follow [KaririCode Specification](https://github.com/KaririCode-PHP/specification)
and [KaririCode DevKit](https://github.com/KaririCode-PHP/devkit) at the pinned,
approved revisions. Reuse official contracts before proposing a local
abstraction. Do not introduce runtime dependencies without demonstrated need.
PHP packages must undergo the applicable quality and security gates locally
and in CI on PHP 8.4 and 8.5. Draft status must not be mistaken for admission.

See the [admission plan](docs/quality/ADMISSION.md) and [portfolio index](https://github.com/KaririCode-PHP/ai-platform/blob/main/docs/architecture/PORTFOLIO.md). The Composer manifest identifies a specification project for local tooling only; it does not export a runtime package or namespace.

The [local draft validation](docs/quality/DRAFT-VALIDATION.md) records what was actually checked.
