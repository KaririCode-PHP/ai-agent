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

## Malformed Unicode fixture regression (2026-12-25)

The independent draft fixture oracle enforces valid Unicode scalar values
before schema validation. RFC 8259 §8.2 describes the interoperability risks
of escaped unpaired surrogates; RFC 8785 §3.2.2.2 requires canonicalization to
terminate on invalid Unicode. See [RFC 8259](https://www.rfc-editor.org/rfc/rfc8259.html#section-8.2)
and [RFC 8785](https://www.rfc-editor.org/rfc/rfc8785.html#section-3.2.2.2).

At baseline `ddf42189881a85b0d8dfd8c81ee42190f1677c81`, 25 malformed controls
were accepted. The regression suite rejects the same 25 controls
covering root strings, object keys, nested values, arrays and schema string
fields, and preserves three valid supplementary-character controls. Run
`python tests/validate_schemas.py` with the repository's pinned fixture dependencies.

Traceability: `KC-AI-011-R09` / `AGENT-NEG-20`.
This is synthetic fixture evidence only. The KaririCode Serializer remains
the production strict JSON mechanism. Runtime behavior and release
admission remain NOT_RUN.
