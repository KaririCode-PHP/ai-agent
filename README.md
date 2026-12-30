# KaririCode AI Agent

[![CI](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/ai-agent/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Spec](https://img.shields.io/badge/Spec-4.12.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.12.0)

Runs what a language model proposed: at most once, after your policy allowed it, and with a record that survives a crash.

A model reads a letter and proposes to pay invoice 42. Paying is not like answering: it moves money, and you cannot take
it back. May this person have it paid? What if they press the button twice? And what if the process dies after the bank
took the order and before your application wrote it down?

With this library the payment is a closure that you hand over in one call. The call stores the request under a key, asks
your policy, and asks it again just before the payment. Then it runs your closure with exactly the arguments that were
approved. The same request never runs it a second time. When nobody can know whether the payment happened, the library
says so, and asks the bank later instead of paying again.

It works in any PHP 8.4 application, without a framework, and keeps one row for each payment in a SQL database. It calls
no model: where the proposal comes from is your choice.

## Contents

- [Status](#status)
- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Status

0.1.0 is the first version. Everything on this page works in it, and every public type is experimental: a later 0.x
version may change it. [KC-AI-011](docs/spec/KC-AI-011.md) says what the library has to do, and which three requirements
are not a part of 0.1.0.

## Overview

The library calls the payment an *effect*. An *invocation* is one proposal, one attempt and one row in the database. One
call does this:

1. **Store.** The request gets a row under its key. A request that came before gets its state, and nothing runs.
2. **Decide.** The person, the tenant and the expiry are compared with the context, and your policy is asked. The
   approval is stored.
3. **Claim.** One worker gets the right to run the effect, and a deadline. Then all of step 2 is done again.
4. **Run.** Your closure gets the arguments that were approved. No transaction is open meanwhile.
5. **Record.** The row says how it ended: it happened, it did not happen, or nobody knows.

A process can die at each of these points. A second call, which your scheduler makes, ends what it left. What no
worker had claimed ends as cancelled. About the rest it asks the provider, and it never runs an effect.

| You want to | Use | See |
|---|---|---|
| run what a model proposed, once | the executor, with a closure of yours | [Usage](#usage) |
| decide who may have it, and with which arguments | a policy of yours | [Usage](#usage) |
| tell a person what happened, also when nobody knows | the state in the answer | [Read the answer](#read-the-answer) |
| pay once when somebody clicks twice | the key | [Choose the key](#choose-the-key) |
| end what a dead process left | recovery, with an authority that asks the provider | [After a crash](#after-a-crash) |
| see the failures that the library caught | a listener | [Notice failures](#notice-failures) |

**What stays in your application.** The library decides when an effect may start, and remembers how it ended. It signs
nobody in and has no permissions: the policy is yours. You choose the key, you call the provider, and you find out what
happened when the outcome is unknown. A loop over several steps is yours too. To get a typed answer from a model, take
[`kariricode/ai-platform`](https://github.com/KaririCode-PHP/ai-platform). To offer tools over the Model Context
Protocol, take [`kariricode/mcp`](https://github.com/KaririCode-PHP/mcp).

## Features

- **Run an effect at most once.** One call stores the request, decides, claims and runs. Of several workers with the
  same request one runs the effect, and the others get its state (`InvocationExecutor`, `EffectOutcome`;
  [Usage](#usage)).
- **Approve exactly what runs.** The person, the tenant, the action, the resource, the tool, the arguments and an expiry
  belong together. Your policy judges the arguments that the effect gets, and another argument is another request
  (`InvocationProposal`, `InvocationIdentity`, `InvocationTarget`, `AuthorizationPolicy`, `AuthorizationBinding`;
  [Usage](#usage)).
- **Know what happened, and know when nobody does.** The answer has the state, the reason, what the effect returned, and
  whether the store holds it. A timeout is unknown and not a failure (`ExecutionResult`, `ExecutionReason`,
  `InvocationState`; [Read the answer](#read-the-answer)).
- **Recover after a crash.** Several workers can do it at the same time. The wait between two questions to the provider
  grows, and after the last one a person decides. A receipt proves one payment and no other (`ReconciliationAuthority`,
  `ReconciliationRecord`, `InvocationLimits`; [After a crash](#after-a-crash)).
- **Keep one row for each invocation.** In SQLite, PostgreSQL, MySQL or MariaDB. It says who asked for what, and when
  each state was reached. It never holds the arguments, the result or the text of a failure (`CheckpointStore`,
  `DatabaseCheckpoints`; [what the store keeps](docs/adr/ADR-002-one-attempt-per-invocation.md#what-the-store-keeps)).
- **Notice each failure that was caught.** A listener gets an event without any private text (`InvocationDisrupted`,
  `Disruption`; [Notice failures](#notice-failures)).
- **Mistakes with a code.** What somebody has to correct is an exception with a fixed text (`AgentCode`,
  `InvalidLimitException`, `OpenTransactionException`, `CorruptRecordException`; [Errors](#errors)).

## Requirements

| Requirement | Needed for |
|---|---|
| PHP ^8.4 with the extensions dom, libxml and mbstring | everything (`kariricode/serializer` asks for the three) |
| `kariricode/contract` ^2.17.2 or ^3.0, `kariricode/exception` ^3.0.1, `kariricode/serializer` ^5.0 | everything (Composer installs them) |
| `kariricode/database` ^5.2, and SQLite, PostgreSQL, MySQL or MariaDB with its PDO driver | the store of the invocations |

## Installation

```bash
composer config repositories.kariricode-ai-agent vcs https://github.com/KaririCode-PHP/ai-agent
composer require -W kariricode/ai-agent kariricode/database   # the second one keeps the invocations
```

The first line is needed for as long as the package is not listed on Packagist. With `-W` Composer may change the version
of a package that is installed already: `kariricode/database` 5.2 needs `kariricode/contract` 2.x, and a project that
has 3.0 gets 2.18 in its place.

Then create the two tables of [`resources/database/agent.sql`](resources/database/agent.sql), for example in a
migration. One file serves all four databases.

## Usage

This example pays invoice 42. The bank is a stand-in and the database is in memory, so it runs without a model, a key or
a network. Save it as `pay.php` and run `php pay.php`.

```php
<?php

use Composer\InstalledVersions;
use KaririCode\AI\Agent\Contract\AuthorizationPolicy;
use KaririCode\AI\Agent\Contract\ReconciliationAuthority;
use KaririCode\AI\Agent\Core\InvocationExecutor;
use KaririCode\AI\Agent\Enum\ExecutionReason;
use KaririCode\AI\Agent\Enum\InvocationState;
use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\EffectOutcome;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationLimits;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

if (!class_exists(InvocationExecutor::class)) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// What your application has already: a bank, the person who signed in, and the context of the request.
$bank = new class {
    public array $receipts = [];
    public function pay(string $invoice, string $key): string { return $this->receipts[$key] = "receipt-{$invoice}"; }
};
$ana = new class implements Identity {
    public string $subject = 'ana';
    public array $roles = ['accountant'], $scopes = [], $claims = ['tenant_id' => 'acme'];
    public function hasRole(string $role): bool { return in_array($role, $this->roles, true); }
    public function hasScope(string $scope): bool { return false; }
    public function hasAnyRole(string ...$roles): bool { return false; }
    public function hasAllScopes(string ...$scopes): bool { return false; }
    public function claim(string $key, mixed $default = null): mixed { return $this->claims[$key] ?? $default; }
    public function isAnonymous(): bool { return false; }
};
$context = new class implements ContextStorage {
    private array $values = [];
    public function store(string $type, object $value): void { $this->values[$type] = $value; }
    public function find(string $type): ?object { return $this->values[$type] ?? null; }
    public function clear(): void { $this->values = []; }
};
$context->store(Identity::class, $ana);

// What you write. First: who may have it?
$policy = new class implements AuthorizationPolicy {
    public function allows(Identity $person, InvocationProposal $proposal): bool
    {
        return $person->hasRole('accountant') && $proposal->target->action === 'invoice.pay';
    }
};
// Did it happen? Recovery asks this after a crash.
$authority = new class($bank) implements ReconciliationAuthority {
    public function __construct(private object $bank) {}
    public function lookup(InvocationIdentity $identity, AuthorizationBinding $binding): ?ReconciliationRecord
    {
        $receipt = $this->bank->receipts[$identity->idempotencyKey] ?? null;

        return $receipt === null ? null : ReconciliationRecord::happened($receipt);
    }
};
// The payment itself. Give the bank a timeout that ends before the deadline.
$key = 'invoice-42-42-42-42';
$pay = static function (array $arguments, DateTimeImmutable $deadline) use ($bank, $key): EffectOutcome {
    $receipt = $bank->pay($arguments['invoice'], $key);

    return EffectOutcome::succeeded("Invoice {$arguments['invoice']} is paid.", $receipt);
};

$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$tables = InstalledVersions::getInstallPath('kariricode/ai-agent') . '/resources/database/agent.sql';
$db->executeStatement((string) file_get_contents($tables));
$now = static fn () => new DateTimeImmutable();
$store = new DatabaseCheckpoints(writer: $db, limits: new InvocationLimits(), now: $now);
$executor = new InvocationExecutor(store: $store, policy: $policy, authority: $authority, now: $now);

// The model proposed the target and the arguments. The key and the ids are yours.
$proposal = InvocationProposal::from(
    identity: InvocationIdentity::from(
        invocationId: 'inv-1',
        correlationId: 'question-7',
        idempotencyKey: $key,
        attemptId: 'attempt-1',
    ),
    target: InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice'),
    arguments: ['invoice' => '42'],
    expiresAt: new DateTimeImmutable('+5 minutes'),
);

$answer = $executor->execute($context, $proposal, $pay);
assert($answer->reason === ExecutionReason::EffectRan && $answer->state === InvocationState::Succeeded);
echo $answer->result, "\n";

// The person presses the button again.
$again = $executor->execute($context, $proposal, $pay);
assert($again->reason === ExecutionReason::Repeated && $again->state === InvocationState::Succeeded);
echo $again->reason->name, ': ', $again->reference, "\n";
```

It prints:

```text
Invoice 42 is paid.
Repeated: receipt-42
```

Take the role away from `ana`, and the reason is `PolicyRefused`. Let `$pay` throw an exception after the payment, and
the state is `Unknown`: the bank has the money, and your application cannot know it.

The `from()` methods return `null` for a value of another form, for example for a key with fewer than 16 characters. A
model can write such a value, so check for it. [One table](docs/spec/KC-AI-011.md#form-of-the-values) has all the forms.

### Read the answer

| `reason` | `state` | What it means |
|---|---|---|
| `EffectRan` | `Succeeded`, `Failed`, `CancelledRemote` or `Unknown` | This call ran the effect, and the state says how it ended |
| `Repeated` | That of the invocation that has the key | The same request came before, and nothing ran now |
| `PolicyRefused` | `Denied` | Your policy said no |
| `ContextChanged`, `Expired`, `Unavailable`, `TakenOver` | `CancelledLocal` | Something else prevented the effect: another person or tenant is in the context, the time was over, a check failed, or another worker ended it |
| `Conflict` | `null` | Another request has the key or one of the ids |
| `Unauthenticated` | `null` | The context has no person of a tenant |

`Unavailable` has no state either when the store did not confirm the request.

What to tell the person depends on the state:

- `Succeeded`: it happened.
- `Failed`, `Denied`, `CancelledLocal` or `CancelledRemote`: it did not happen, and it cannot happen any more.
- Another state, or none: this call cannot say it. Tell them so, and that they should not do it again in another way.
  The same request under the same key can ask later, and gets the state of then.

`stored` is `false` when the store does not hold that state, because another worker took over or the database failed.
The state is still what this call knows, and recovery has to find it out again.

### Choose the key

The key stands for one thing that may happen once, such as the payment of invoice 42. Your application makes it from
that thing. A model does not choose it, and a second click is no reason for another one.

A request uses its key up, also when it is denied or cancelled. To try again, take a new key, for example with the
number of the try at its end. Do that only after a state that says that the effect did not happen.

When several persons may ask for the same thing, ask your policy before the call too. Otherwise a person who may not
have it uses the key up, and the next one gets `Conflict`.

### After a crash

Let a scheduler call this, for example once a minute:

```php
// illustrative: goes on from the example above
$executor->recover(100);   // takes up to 100 invocations whose worker did not come back in time
```

It ends what no worker had claimed. About the rest it asks your authority:

| Your authority returns | The invocation |
|---|---|
| `ReconciliationRecord::happened()`, with a receipt | `succeeded` |
| `ReconciliationRecord::didNotHappen()`, with what proves it | `failed`. Say this only when it cannot happen any more |
| `null`: a timeout, or nothing found yet | `unknown`, and it is asked again later |

With the default limits it asks 14 times in about three and a half days. After that the invocation waits for a person,
and [one statement](docs/architecture/INVOCATION_LIFECYCLE.md#recovery) finds it.

### Notice failures

When your policy, your closure, your authority or the database fails, the library goes on with what is safe. A listener
hears about each of these failures:

```php
// illustrative: goes on from the example above, with the event dispatcher of your application
$executor = new InvocationExecutor(
    store: $store,
    policy: $policy,
    authority: $authority,
    now: $now,
    listener: $dispatcher->dispatch(...),   // gets an InvocationDisrupted
);
```

The event has the ids, the tenant, the reason and the class of the exception, and never its text. The exception itself
is in `$answer->failure`, for the log of your application alone: it can hold a statement of the database or data of the
provider. The library never stores it. Recovery returns no such answer, so let your authority log its own failures.

## Limits

The library does not:

- call a model, choose a tool, plan steps or loop over answers;
- ask a second person for an approval, watch a budget, or exchange messages with other systems. These are the
  requirements R04, R08 and R09 of [KC-AI-011](docs/spec/KC-AI-011.md);
- keep the arguments or the result of an effect. Whoever asks again gets the state and the reference. To give the
  earlier answer again, store it yourself, inside the effect;
- delete anything. [Two statements](docs/adr/ADR-002-one-attempt-per-invocation.md#how-long-and-how-to-delete) do that
  when a request cannot come again.

Know these as well:

- It is at most once, not exactly once. When the provider cannot be asked, an unknown outcome waits for a person.
- An effect that takes longer than its deadline cannot be stopped.
- At most once holds as long as the database keeps what it confirmed. The last rows can be missing after a crash with
  `synchronous_commit=off` in PostgreSQL or `innodb_flush_log_at_trx_commit` other than 1 in MySQL and MariaDB, after a
  failover to a replica that was behind, and after a restored backup. The same request then runs again.
- An invocation costs four writes, each committed by itself. A plain read does not need them: ask your policy with the
  person of the context, and read.
- The store needs a connection to the primary server, with autocommit on and without an open transaction. So your own
  rows and the invocation never commit together. When the effect is only a row in your own database,
  [`kariricode/idempotency`](https://github.com/KaririCode-PHP/idempotency) is the better choice.
- A connection that the server has closed does not come back. `execute()` then answers `Unavailable` each time, and
  `recover()` throws what the database said. Build the connection, the store and the executor again.
- The clocks of all workers have to agree. With the default limits, one that is more than 30 seconds ahead can take over
  an effect that still runs. It does not run it again, but the outcome is unknown then.
- The tenant is the claim `tenant_id` of the person. You cannot choose another name.
- An effect can return an id that is already the evidence of another invocation. Both are stored, because an effect that
  happened is never lost. [One statement](SECURITY.md#one-receipt-for-two-invocations) finds such a pair.

## Architecture

```text
your application
  └─ InvocationExecutor              stores, decides, claims, runs and records
       ├─ AuthorizationPolicy        yours: may this person have it?
       ├─ a closure                  yours: calls the provider
       ├─ ReconciliationAuthority    yours: asks the provider whether it happened
       ├─ a listener                 yours: hears about failures
       └─ DatabaseCheckpoints        one row for each invocation, in SQL
```

No transaction is open while your policy decides, while the effect runs and while the authority asks.

| Folder | What is there |
|---|---|
| `src/Contract` | The interfaces of the policy, the authority and the store |
| `src/Core`, `src/ValueObject`, `src/Enum`, `src/Event` | The executor, the values, the states and the event. They know no SQL |
| `src/Integration/Database` | The store. It is loaded only when you use it |
| `src/Exception` | The mistakes and their codes |
| `resources/database` | The tables |

## Ecosystem

- [kariricode/database](https://github.com/KaririCode-PHP/database) opens the connection of the store.
- [kariricode/authorization](https://github.com/KaririCode-PHP/authorization) can decide inside your policy.
- [kariricode/ai-platform](https://github.com/KaririCode-PHP/ai-platform) gets a typed answer from a model, with a limit
  on the cost.
- [kariricode/mcp](https://github.com/KaririCode-PHP/mcp) offers tools of your application over the Model Context
  Protocol.
- [kariricode/ai-knowledge](https://github.com/KaririCode-PHP/ai-knowledge) finds passages of your documents that this
  person may read.

None of the four AI libraries needs another one.
[The portfolio](https://github.com/KaririCode-PHP/ai-platform/blob/main/docs/architecture/PORTFOLIO.md) says which of
them does what.

## Errors

What prevents an effect is an answer. An exception means that somebody has to correct something first:

| Code | Exception | Family | When |
|---|---|---|---|
| `AIA_5800` | `InvalidLimitException` | Configuration | A limit is out of its range, or the lease is not longer than the effect |
| `AIA_5801` | `OpenTransactionException` | Configuration | The connection of the store is inside a transaction of your application, or its autocommit is off |
| `AIA_5802` | `CorruptRecordException` | Runtime | A row of an invocation was changed by hand or is damaged. A person has to look at it |

`Configuration` is for you: the code or the set-up is wrong. With `Runtime` the data is not what it was. The families
are those of [kariricode/exception](https://github.com/KaririCode-PHP/exception), and `AgentCode` holds the codes.

When `execute()` throws one of them, nothing ran. `recover()` also throws what the database threw, because "nothing is
left" would be a false answer.

## Conformance

| Standard | |
|---|---|
| [KaririCode Specification](https://github.com/KaririCode-PHP/specification) | 4.12.0. The [quality record](docs/quality/QD-V4120-COMPLIANCE.md) has the measured value of each gate |
| ARFA 1.3 | Level 1. [KC-AI-011](docs/spec/KC-AI-011.md#arfa-13) says where each principle is |
| OWASP ASVS 5.0 | Level 2. [SECURITY.md](SECURITY.md#asvs-50) has a place for each requirement of levels 1 and 2: its tests, or the reason why it is yours or does not apply |

The requirements of the library itself are in [KC-AI-011](docs/spec/KC-AI-011.md), and
[tests/traceability.csv](tests/traceability.csv) names the tests behind each of them.

## Compatibility

Releases follow [Semantic Versioning](https://semver.org/). Before 1.0 a minor release may change the API, and the
changelog says how to upgrade. `composer require` writes `^0.1.0`, which takes no other minor release by itself.

| Tier | What | Promise |
|---|---|---|
| `@experimental` | Every type that this page names, and the tables in `resources/database/` | A minor release may change them |
| `@internal` | The other types, and the members with that mark | None. Do not use them |

The numbers of the error codes keep their meaning. The texts of exceptions and the speed are no part of the promise.
[ADR-003](docs/adr/ADR-003-no-stable-type-yet.md) says why no type is stable yet, and what has to be settled first.

PHP 8.4 and 8.5 are tested, with SQLite 3, PostgreSQL 17, MySQL 8.4 and MariaDB 10.11.

## Development

The tools come from [KaririCode DevKit](https://github.com/KaririCode-PHP/devkit) (`kcode`), in the release that the
[workflow](.github/workflows/ci.yml) names.

```bash
composer install
kcode init
composer check       # style, analysis, complexity, all suites, mutation, documents
composer security    # advisories, secrets and the tests of the refusals
```

[CONTRIBUTING.md](CONTRIBUTING.md) has the setup, the gates and the rules.

## Documentation

- [Life of an invocation](docs/architecture/INVOCATION_LIFECYCLE.md): the states, who may change them, and what happens
  after a crash
- [KC-AI-011](docs/spec/KC-AI-011.md): what the library must do, and the tests that show it
- Decisions: [one attempt and one row for each invocation](docs/adr/ADR-002-one-attempt-per-invocation.md),
  [waiting is computed and never stored](docs/adr/ADR-001-derived-waiting.md),
  [no stable type yet](docs/adr/ADR-003-no-stable-type-yet.md)

The documentation of each public type is in its source file, with an example that runs.

## Security

[SECURITY.md](SECURITY.md) has the threat model and says how to report a vulnerability in private. Do not open a public
issue for one.

## Contributing

[CONTRIBUTING.md](CONTRIBUTING.md) has the setup and the rules. Questions and ideas are welcome as
[issues](https://github.com/KaririCode-PHP/ai-agent/issues). A pull request has to pass `composer check`.

## Changelog

[CHANGELOG.md](CHANGELOG.md)

## License

[MIT](LICENSE) © Walmir Silva / KaririCode Framework
