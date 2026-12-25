# Local draft validation

Date: 2026-12-22. Scope: the draft repository files, before the initial pull
request. Not a quality-admission record or runtime release attestation.

- PHP CLI 8.4.28 and official published DevKit 1.11.0 PHAR verified against
  SHA-256 `82047183eab9347d7a4f982b4caa67a4221c275b5a44e360f3b6154638729dcd`.
- `kcode --no-docker docs:lint`: no issues.
- `kcode --no-docker secret:scan`: zero findings (the scanner's scope is
  credential patterns, not full ASVS verification).
- Composer 2.11.4 `validate --strict`: passed; `audit --locked --abandoned=fail`:
  no packages to audit. The lock has no production or dev PHP dependencies.
- 2 schema definitions, 5 positive cases, 27 negative cases and the full SHA-256 fixture linkage passed; JSON Schema validator 4.26.0.
- Local relative Markdown links, JSON parsing and workflow YAML parsing passed.

The draft verification workflow runs on PHP 8.4 and 8.5; CI results must be
read on the exact pull request revision. No runtime code or release exists.
PHPUnit, PHPStan, Psalm, CS-Fixer, mutation, benchmark, full security scan,
Specification admission, independent ARFA and ASVS evidence remain NOT_RUN.
No levels are declared. See [admission plan](ADMISSION.md).

## Exact numeric fixture regression (2026-12-25)

The draft parser preserves decimal precision before JSON Schema validation.
Fractional values rounded to integers by binary floating-point are rejected;
non-finite numeric input is rejected, and mathematically integral decimal and
exponent tokens remain compatible with Draft 2020-12. These checks exercise
synthetic fixtures only, not the production serialization or runtime admission.
