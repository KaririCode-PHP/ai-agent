# Contributing to kariricode/ai-agent

## Setup

```bash
composer install     # the runtime, from composer.lock
kcode init           # the tools pinned in devkit.php, into .kcode/
```

[KaririCode DevKit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs them with the
configuration of this repository. Install the release that [`.github/workflows/ci.yml`](.github/workflows/ci.yml) pins
by version and SHA-256.

PHP needs the extensions pcntl, pdo_sqlite and posix for the suites, and pcov or Xdebug for the mutation tests. No
server is needed: the tests keep the invocations in SQLite, and the provider of the crash tests is a file.

## Gates (KaririCode Specification 4.12.0 §29.1)

| Command | Passes when |
|---|---|
| `composer cs-check` | no file has to be fixed (PER Coding Style, `@PER-CS3x0`) |
| `composer phpstan` | level max with the strict rules on `src` and `tests`, no error, cognitive complexity up to 15 in a method |
| `composer psalm` | level 1 on `src`, no error |
| `composer complexity` | cyclomatic complexity up to 10, nesting up to 3, parameters up to 4, without an exception |
| `composer perf-audit` | no finding of the KC-PERF rules |
| `composer test` | every suite is green. Risky tests, warnings, notices and deprecations fail |
| `composer coverage` | the tests run at least 90% of the statements of the domain, and at least 80% of all in `src` |
| `composer mutation` | at least 80% of the mutants are found, of all and of those that are covered |
| `composer docs-check` | the documents pass the linter, their links and their examples work |
| `composer check` | all of the above except the coverage, in this order |
| `composer spec-check` | the package fits the specification: its manifest, its configuration and its documents |
| `composer security` | valid manifest, no advisory in both locks, no secret in the tree, the refusals are green |

Not in this table and not in CI: the taint analysis, the code rules and the configuration rules of §24.2
(`kcode security:scan`). Run them before a release.

CI runs the commands on PHP 8.4 and 8.5, and the suites once more with the lowest versions that `composer.json` allows.
It also runs the integration tests on PostgreSQL, MySQL and MariaDB. To do that yourself, name a server:

```bash
AGENT_DATABASE=postgresql://postgres@127.0.0.1:5432/agent composer test-integration
```

`mysql://` and `mariadb://` work too. Each test drops the two tables and makes them again, so name a database that
belongs to the tests alone. PHP needs pdo_pgsql or pdo_mysql then.

## Rules

- Begin with [KC-AI-011](docs/spec/KC-AI-011.md) and [Life of an invocation](docs/architecture/INVOCATION_LIFECYCLE.md).
  A change of what the library promises changes the text, the table `tests/traceability.csv` and the tests together.
  `TraceabilityTest` compares them.
- `src/Contract`, `src/Core`, `src/Enum`, `src/Event` and `src/ValueObject` know no SQL. `kariricode/database` is used in
  `src/Integration/Database` only. `StructureTest` checks it.
- Only `InvocationExecutor` runs an effect, and only a claim gives it the right to. `DispatchTest` checks who can make a
  `Dispatch`.
- A state changes only as `InvocationState::canBecome()` says, in one write that names the revision and the fence that
  the worker saw. The one exception is evidence, which locks the row.
- No transaction is open while the policy decides, while the effect runs and while the authority asks.
- A failure before the effect prevents it. After the effect nothing is an exception, because the caller has to learn
  what happened. An outcome that nobody knows is `unknown`, never `failed`.
- What can happen in a correct program is a value: a case of an enum, or `null`. An exception means that somebody has to
  correct something.
- An exception has one final class for each failure, fixed sentences in named constructors and typed data.
  `ExceptionShapeTest` checks the form.
- A row, an event and an exception of this library never hold the arguments, the result or the text of a failure.
- A type is `@experimental` or `@internal`. A public type says what it needs and what it does, and has an example that
  runs. `ApiSurfaceTest` checks it.
- A value object does not write itself. `StoredCheckpoint` turns an invocation into a row and back.
- The time comes from a closure, and nothing is kept in a static property.
- A correction comes with a test that fails without it. The name of a test is a sentence that says what holds. A test of
  a refusal is in the group `fail-closed`.
- At most four parameters in a method, and names for the arguments from three on. No `*Interface`, `*Manager` or
  `*Helper`. `CodingRulesTest` checks it.
- Everything in this repository is in English. Commits follow Conventional Commits.

## Codes

`kariricode/exception` keeps 5800 to 5899 with the prefix `AIA` for this library. [The README](README.md#errors) lists
the ones in use, and `AgentCode` holds them. A new failure takes the next number. A number is never used for something
else.

## Decisions

Decisions are in `docs/adr/` (context, decision, consequences, alternatives, references). An accepted record is not
edited. A later one replaces or refines it.
