# Admission plan

Normative baseline: Specification 4.9.0 (§§8, 17, 19, 24, 29–32), ARFA 1.3,
OWASP ASVS 5.0. The archived draft's 4.8.1 label was corrected against the
pinned Specification revision. This is a plan, not a release quality record.

| Gate | Required runtime outcome | Current scope |
| --- | --- | --- |
| Documentation | Complete spec, coherent contracts, valid examples and links | Draft artifacts can be checked |
| Quality | PHPUnit, coverage floors, PHPStan max, Psalm 1, PER-CS 3.0, complexity, conformance | Development checks for internal policy and checkpoint preparation; full admission NOT_RUN |
| Mutation | Domain MSI and covered MSI at least 80% | Development checks for internal policy and checkpoint preparation; full admission NOT_RUN |
| Performance | Algorithmic audit; measured lanes when required, reproducible benchmark | Development algorithm audit; integrated execution benchmarks NOT_RUN |
| Security | Official security scan and secret scan; applicable ASVS evidence | Runtime security NOT_RUN; document secret scan separately |
| Architecture | ARFA level reviewer and behavioral evidence, fail-closed admission | NOT_RUN; level not declared |
| Supply chain | Pinned tools/locks; verified PHAR; read-only CI; SHA-pinned actions; dependency audit, SBOM, admitted artifact provenance and signed tag | Development dependency lock, audits and SBOM; signed release admission NOT_RUN |

## Development CI provenance

The development workflow verifies the admitted DevKit 1.12.1 PHAR before
executing it: the versioned signed tag object, exact source commit, PHAR and
bundle digests, and the build attestation restricted to the official DevKit
main-branch CI workflow and GitHub-hosted runners. It uses a GitHub CLI 2.108.0
Linux amd64 archive pinned to the SHA-256 published in the official release
asset metadata, not an ambient verifier. The archive digest is the reviewed
bootstrap trust input, not a separate affirmation of CLI artifact attestation.
The [official DevKit release documentation](https://github.com/KaririCode-PHP/devkit/blob/c75a510b96f5e487deff481584792ab7a89f9ca4/docs/RELEASES.md)
explains the consumer verification process. Runtime and DevKit dependency
locks and the existing development gates remain unchanged.

This strengthens engineering-tool provenance only. It neither admits the
component nor declares an ARFA/ASVS level, supplies the independent G6 owner
policy, or resolves the declared Specification 4.9.0 versus the released
DevKit's embedded 4.8.1 mismatch.

Root tool configurations and lockfiles accompany the first internal policy. See [A1 lifecycle policy](A1-LIFECYCLE-POLICY.md), [A1 binding and checkpoint candidate](A1-BINDING-CHECKPOINT.md), [A1 persistence proof](A1-PERSISTENCE-PROOF.md), and [A2 cooperative outbox proof](A2-OUTBOX-PROOF.md).
For release, record individual check commands, budgets, measured values and
raw evidence in `docs/quality/QD-V490-COMPLIANCE.md`, including manual G2/G3
review. Use official commands discovered from the pinned DevKit, not invented
aliases. No gate, baseline or threshold may be relaxed to manufacture a pass.
