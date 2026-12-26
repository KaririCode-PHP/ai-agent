# Security Policy

This repository contains proposed design, verification material and an internal lifecycle policy, not a released
runtime implementation. Report weaknesses in the official specifications privately
through [GitHub security advisories](https://github.com/KaririCode-PHP/ai-agent/security/advisories/new)
or [security@kariricode.org](mailto:security@kariricode.org).
Do not submit credentials, customer information, or production dumps.

Application teams are responsible for their integration and operations. This
policy is not an additional warranty, a service-level commitment, incident
response for third-party systems, or permission to test any system. It does
not change the applicable license or legal obligations.

No runtime version is supported yet. No ASVS level is declared; a draft schema
is not certification. Runtime releases require independent evidence, the
official security gate and the release-admission process.

## A1 development boundary

The internal lifecycle query cannot dispatch effects, verify authorization, perform reconciliation or persist a state. Only an authenticated, independently verified observation may be classified by a trusted runtime. Selecting an observation enum is not evidence of its fact. Untrusted model output must never choose an observation directly. The complete ASVS assessment and owner-controlled security policy remain outstanding.

The binding reads actor and a verified tenant claim from the host context and compares a target before authorization or dispatch-intent preparation. It does not evaluate authorization policy, verify approval or establish a grant. The checkpoint prepares a new immutable snapshot but does not persist it; no atomic or exactly-once claim is made. See [A1 binding and checkpoint candidate](docs/quality/A1-BINDING-CHECKPOINT.md).

A separate [development persistence proof](docs/quality/A1-PERSISTENCE-PROOF.md) uses the published Database package only as a dev dependency on disposable databases. It is not an application authorization control, persisted-state hydrator, or an effect-dispatch API. The Database admission dependency and owner-controlled G6 remain outstanding.

The [cooperative outbox proof](docs/quality/A2-OUTBOX-PROOF.md) atomically commits a **synthetic local database counter** with its inbox receipt and acknowledgement. It cannot dispatch external operations, does not establish exactly-once delivery across external systems, and must not be used as a production effect boundary.
