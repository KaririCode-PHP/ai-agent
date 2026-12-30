# QD-V4120-COMPLIANCE: kariricode/ai-agent

Quality record of version 0.1.0 against KaririCode Specification 4.12.0 (§29.4).
The gates ran on 2026-12-30 on revision [`8931ff8ed`](https://github.com/KaririCode-PHP/ai-agent/commit/8931ff8ed42c19c50e1fe749ae4b2c83123c9eb9),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results, the day of the release and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.12.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, is decided from the receipt of the exact commit of the release (§24.7), so its
result cannot be in this file: the GitHub release publishes the receipt and the SHA-256 of its `SHA256SUMS`.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | no file to fix | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 104 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 28 files, 0 findings, 0 accepted | pass |
| Instruction counts | `kcode perf:cachegrind` | required on the request path or with a stated performance number (§13.4) | none declared: the README states no performance number, and an application runs it for an action that a model proposed, not for every request (E-078) | not applicable |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 453 tests, 3,734 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.77% (436 of 437), domain 99.47% (188 of 189); branches: 98.40% (430 of 437); counted on a copy of `src/` in which the 6 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist (a lower bound: 5 tests that Xdebug cannot follow in a useful time left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 98%, 557 mutants, 11 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 26 tests, 999 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 297 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 7 checks passed, 1 warning | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 22 run, 2 illustrative | pass |

The one warning of `kcode spec:check` says that DevKit 1.15.0 checks against Specification 4.11.0. Neither 4.11.1 nor
4.12.0 changed a check of that command.

## Reproduction

[CI run 52819080073](https://github.com/KaririCode-PHP/ai-agent/actions/runs/52819080073) ran every check above except coverage,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`. Xdebug 3.4.5 had one correction there, a bounds check that it lacks when a generator resumes and without which it can end the process.

## Not automated

An independent reviewer decided these gates on 2026-12-30, on revision
`8931ff8ed42c19c50e1fe749ae4b2c83123c9eb9`. The reviewer is an AI agent (Claude) that wrote
none of the changes, apart from the wording of the corrections it asked for. Another such agent had
reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | README, CHANGELOG, SECURITY, CONTRIBUTING, AGENTS, the three decision records, the life cycle guide and KC-AI-011 were read against the code. The package as Composer delivers it was installed in an empty project, where the first example of the README, the examples for recovery and for the listener, and those of three classes ran with the results that they promise. |
| G3: a manual review for P0 issues | Accepted, no P0 | On PostgreSQL 17 three workers sent about 51,000 calls with the same keys while the server ended their sessions at random: no effect ran twice, none ran without a stored record, and no answer or record contradicted an effect. A lost session, a transaction of the caller, nested calls, a person who changes during the call and unusual arguments or times gave no other result either, on SQLite and on PostgreSQL. |
| G4: the declared levels have evidence | Accepted | README, SECURITY.md, composer.json and KC-AI-011 declare ARFA 1.3 level 1 and ASVS 5.0.0 level 2. The levels in the map equal the text of the standard for all 253 requirements of levels 1 and 2, and the rows for V2.3.3, V2.3.4, V8.3.2, V8.4.1, V13.2.2, V15.4.2, V16.3.4, V16.5.2 and V16.5.3 were checked in the code and in the tests that they name. |

The decision covers the commits after that revision as well: they add 5 corrections of documents in the reviewer's own words and this record,
and change nothing else.

The review before this one had found that a PostgreSQL session that the server ends looked like an open transaction. That is
corrected: every later call answers `Unavailable`, a new connection goes on, and the effect ran at most once.

Tried, and it held: three workers that sent about 51,000 calls with the same keys while their sessions were ended at
random, with the default isolation and with serializable; open transactions of five kinds, also begun inside the policy,
the clock and the effect; a policy that changes the person or the tenant; arguments that are objects, contain themselves
or are 512 levels deep; and a database login that may only select, insert and update.

`kariricode/database` 5.2.0 still requires Contract 2.x. An application that uses both gets a 2.x version of it today,
although this library accepts 3.0 as well.

The review ran on PHP 8.4 with SQLite and PostgreSQL 17. It did not cover MySQL, MariaDB and PHP 8.5, which the CI run
above covers, nor a failover, a replica, a connection pooler or a real provider. It took static analysis, the coverage and
the mutation score from the results above.
