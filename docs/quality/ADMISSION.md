# Admission plan

Normative baseline: Specification 4.10.0 (§§8, 17, 19, 24, 29–32), ARFA 1.3,
OWASP ASVS 5.0. The package retains its previously verified Specification
4.9.0 declaration pending complete applicable 4.10.0 evidence. E-097 defines
the separate documentation portal admission scope; PHP component gates remain
unchanged. E-098 allows an explicitly owner-selected, separately admitted
OpenGrep rule provider without reducing the security controls. No engine or
owner policy is selected by this adoption. This is a plan, not a release
quality record.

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

The development workflow verifies the admitted DevKit 1.13.0 PHAR before
executing it: the versioned signed tag object, exact source commit, PHAR and
bundle digests, and the build attestation restricted to the official DevKit
main-branch CI workflow and GitHub-hosted runners. It uses a GitHub CLI 2.108.0
Linux amd64 archive pinned to the SHA-256 published in the official release
asset metadata, not an ambient verifier. The archive digest is the reviewed
bootstrap trust input, not a separate affirmation of CLI artifact attestation.
The [official DevKit release documentation](https://github.com/KaririCode-PHP/devkit/blob/bc3bd674e5ec4aa685ead489cbe4174bf8d12015/docs/RELEASES.md)
explains the consumer verification process. Runtime and DevKit dependency
locks and the existing development gates remain unchanged.

This strengthens engineering-tool provenance only. It neither admits the
component nor declares an ARFA/ASVS level, supplies the independent G6 owner
policy, or establishes Specification 4.10.0 conformance. The released PHAR
embeds the Specification 4.10.0 manifest at the signed source revision
2e04f0f1a913da6c5cb54253953eaa80fae3eb3e. The declaration check must still
fail for exactly the missing ARFA/ASVS levels and warn for the retained 4.9.0
verification declaration; it is not an admitted component.

Root tool configurations and lockfiles accompany the first internal policy. See [A1 lifecycle policy](A1-LIFECYCLE-POLICY.md), [A1 binding and checkpoint candidate](A1-BINDING-CHECKPOINT.md), [A1 persistence proof](A1-PERSISTENCE-PROOF.md), and [A2 cooperative outbox proof](A2-OUTBOX-PROOF.md).
For release, record individual check commands, budgets, measured values and
raw evidence in `docs/quality/QD-V4100-COMPLIANCE.md`, including manual G2/G3
review. Use official commands discovered from the pinned DevKit, not invented
aliases. No gate, baseline or threshold may be relaxed to manufacture a pass.

## Serializer 4.0.1 dependency refresh

Composer 2.11.4 resolved and installed signed Serializer v4.0.1 at source
`ea9933f7cb4df7059df6058733715f198a2798ad`; all other package versions
remain unchanged. At the PR #7 working tree based on `4bb5975`, PHP 8.4.29
and admitted DevKit 1.14.2 passed 174 tests / 584 assertions, PHPStan maximum,
Psalm level 1, style, 35 methods within complexity budgets, performance audit
(13 files, no findings), documentation (one executable example) and secret
scan. No runtime or test source changed. This is development evidence, not
admission; hosted CI and exact-candidate gates remain necessary. Serializer
still requires Exception 2.x until its own compatibility candidate is admitted.

The AI-004 stack (PR #8, based on `f72706a`) independently passed the
same dependency refresh: 181 tests / 647 assertions, PHPStan and Psalm,
style, 41 methods within complexity budgets, 17 files with zero
performance-audit findings, documentation and secret scan. All runtime and
test source is unchanged relative to that branch. No admission is claimed.

The AI-005 stack (PR #9, based on `5f362c2`) independently passed the
same dependency refresh: 194 tests / 789 assertions, PHPStan and Psalm,
style, 78 methods within complexity budgets, 28 files with zero
performance-audit findings, documentation and secret scan. The operational
persistence, recheck and reconciliation code and test source are unchanged.
No admission is claimed; exact merged-candidate CI is required.
