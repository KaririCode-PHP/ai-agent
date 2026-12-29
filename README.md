# KaririCode AI Agent

[![CI](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Status](https://img.shields.io/badge/status-internal%20development-orange)](#limits)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20target-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20target-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.10.1%20target-blue)](https://github.com/KaririCode-PHP/specification/tree/365d2b1a5f37f0fce8b7a4ce09591a8107ae6b1e)

Runs an effect that a model proposed at most once: authorized, recorded, and reconciled after a crash.

**Unreleased v0.3.0 design and internal development candidate.** The namespace presently contains internal PHP lifecycle and immutable checkpoint-preparation types; there is no supported public Agent API, packaged runtime or admitted Composer release.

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

The approved design targets the following capabilities; this is not an implemented feature list:

- Explicit invocation lifecycle with absorbing terminal states and a nonterminal unknown state.
- Separation of model proposals, authorized decisions and executed effects.
- Persistent idempotency keys, canonical request digests, revisions and cooperative fencing.
- Independent reconciliation evidence; no blind retries or inferred cancellation.

The current candidate contains internal lifecycle classification, immutable
request/checkpoint value types and the AI-004 pre-dispatch authorization
recheck. The AI-005 development stack additionally supplies optional database checkpoint, outbox, inbox and dispatch-claim adapters under review. None is an admitted production integration. The recheck is not an integrated tool executor. Separate development fixtures demonstrate
durable state and cooperative local outbox/inbox behavior on disposable
databases. The fixtures are not production services, and the internal
types are not a supported application-facing execution API. See
[A1 binding and checkpoint](docs/quality/A1-BINDING-CHECKPOINT.md),
[A1 persistence proof](docs/quality/A1-PERSISTENCE-PROOF.md) and
[A2 outbox proof](docs/quality/A2-OUTBOX-PROOF.md).

## Requirements

- PHP ^8.4 and Composer for the candidate's internal development types,
  locked dependencies and documentation checks.
- [KaririCode Specification 4.10.1](https://github.com/KaririCode-PHP/specification/tree/365d2b1a5f37f0fce8b7a4ce09591a8107ae6b1e), ARFA 1.3 and OWASP ASVS 5.0 as prospective admission standards.
- [KaririCode Contract](https://github.com/KaririCode-PHP/contract) 2.17.2
  and [KaririCode Serializer](https://github.com/KaririCode-PHP/serializer/releases/tag/v5.0.0)
  5.0.0 as selected by the current Composer lock. The lock also selects
  Exception 3.0.1 transitively through Serializer. These are the candidate's
  existing dependencies, not evidence of Agent admission.
- The optional [operational stores](docs/quality/AI-005-STORES.md) use
  `kariricode/database` ^5.1.1. The development checkout installs it through
  `require-dev`. A consumer selecting these adapters must install it directly.
  The lifecycle types do not require a database.
- Python 3.10+ for specification fixtures only; no production dependency is introduced.

## Installation

There is no admitted release or supported Packagist install command. To
inspect the internal development candidate preserved in
[PR #7](https://github.com/KaririCode-PHP/ai-agent/pull/7), clone its working
branch and install its committed Composer lock:

```bash
git clone --branch work/ai-integration https://github.com/KaririCode-PHP/ai-agent.git
cd ai-agent
composer install --no-interaction --no-plugins --no-scripts
```

This installs the selected dependencies and development namespace only.
All existing lifecycle and checkpoint types are marked `@internal`. Do not
use the branch as a stable application dependency.

## Usage

### Local development preview (internal value only)

There is no supported public Agent API yet. The following deterministic
developer preview runs an existing immutable revision value from this
candidate. It neither performs an invocation nor creates an agent,
authorization, persisted checkpoint, tool call or external effect.

After the locked Composer install, save this complete example as
`quickstart.php` in the candidate repository root and run
`php -d zend.assertions=1 quickstart.php`.

```php
<?php

declare(strict_types=1);

require_once 'vendor/autoload.php';

use KaririCode\AI\Agent\Invocation\InvocationRevision;

$initial = InvocationRevision::initial();
assert($initial->value === 0);

$next = $initial->next();
assert($next instanceof InvocationRevision);
assert($next->value === 1);
assert($initial->value === 0);

echo $initial->value, ' -> ', $next->value, PHP_EOL;
```

Expected output: `0 -> 1`. The initial value remains unchanged. This is
a local preview of an internal type, not a supported integration example
or a persisted state revision.

### Contract fixtures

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

- Internal types classify and prepare immutable changes; no integrated model
  orchestration, agent executor, queue worker, approval service, production
  effect handler, persistence adapter, verifier or tool executor is released.
- The A1/A2 database tests are development proofs on disposable data, not a
  production durable store or a guarantee about an external provider or broker.
- A state query, revision value, or proposed checkpoint is not execution
  authority or evidence of a committed effect.
- Runtime authorization and independent reconciliation admission remain
  pending. The component has no admitted ARFA or ASVS level.

## Architecture

Planned runtime boundary: model proposal → trusted authorization and budget reservation → durable invocation → tool execution → terminal state or reconciliation. Depend on approved ports rather than concrete providers.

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
| Specification 4.10.1 | Normative target; package verification declaration stays at 4.9.0 pending full admission evidence |
| ARFA 1.3 | No level declared |
| ASVS 5.0 | No level declared |
| Draft fixture checks | See [local verification](docs/quality/DRAFT-VALIDATION.md) |
| Runtime quality, security and performance | Development only; full admission NOT_RUN |

See the [admission plan](docs/quality/ADMISSION.md). The candidate CI pins
signed DevKit 1.14.0, which carries Specification 4.10.1; the newer signed
[Specification 4.10.3](https://github.com/KaririCode-PHP/specification/releases/tag/v4.10.3)
is available for the forthcoming runtime review. The declared 4.9.0
verification status has not been promoted. Documentation, schema validation
and internal fixture proofs are not runtime certification.

## Compatibility

Draft schemas and internal PHP types may change before the first approved
release. No public PHP API, wire-format compatibility promise or release
tag exists. Future compatibility
is governed by Semantic Versioning and Specification §32.

## Development

Use the signed, admitted [DevKit 1.14.0](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.14.0),
following its consumer verification procedure and the exact pinned values in
[CI](.github/workflows/ci.yml). Verify provenance before executing the PHAR,
then run the applicable draft checks locally:

```bash
composer validate --strict
composer install --no-interaction --no-plugins --no-scripts
kcode --no-docker init
composer docs-check
python3 tests/validate_schemas.py
```

The [CI workflow](.github/workflows/ci.yml) verifies the draft documentation
and internal development checks on PHP 8.4 and 8.5. Consult its exact
commit result; these documentation commands are not the full admission suite. Full runtime admission still requires independent evidence and the owner-controlled security policy. See [A1 lifecycle policy](docs/quality/A1-LIFECYCLE-POLICY.md).

## Documentation

- [KC-AI-011: One governed invocation of an effect](docs/spec/KC-AI-011.md)
- [Life of an invocation](docs/architecture/INVOCATION_LIFECYCLE.md)
- [ADR-001: Waiting is derived](docs/adr/ADR-001-derived-waiting.md)
- [ADR-002: One attempt per invocation](docs/adr/ADR-002-one-attempt-per-invocation.md)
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
