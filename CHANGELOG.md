# Changelog

Every release and what changed in it, for the people who use the library. Versions follow
[Semantic Versioning](https://semver.org/). Before 1.0.0 a minor release can change a public type, and its section says
how to upgrade.

## [Unreleased]

### Documentation

- The README installs the library and `kariricode/database` with one command. With the two commands of 0.1.0 Composer
  refused the second one: the first had installed `kariricode/contract` 3.0, and `kariricode/database` 5.2 needs 2.x.

## [0.1.0] - 2026-12-30

The first release.

### Added

- One call that runs what a model proposed, at most once (`InvocationExecutor::execute()`). It stores the request, asks
  your policy, claims the right to run, and calls your closure with the arguments that were approved and a deadline. Of
  several workers with the same request one runs it.
- An approval that belongs to one request (`AuthorizationPolicy`): the person and the tenant from the authenticated
  context, the action, the resource, the tool, the arguments and an expiry. Just before the effect all of that is
  compared again, and the policy is asked again. A failure of the policy, the clock or the database prevents the effect.
- An answer that says what is known (`ExecutionResult`): the state, the reason, what the effect returned, whether the
  store holds it, and the exception that was caught. An effect that throws or does not know leaves the state `Unknown`.
- A key for each thing that may happen once. The same request under the same key gets the state of the first one.
  Another request under that key is a conflict, and so is an invocation id or an attempt id that is used.
- Recovery after a crash (`InvocationExecutor::recover()`). It ends what no worker had claimed. About the rest it asks
  your `ReconciliationAuthority`, with longer and longer waits, and it never runs the effect. After the last time the
  invocation waits for a person.
- Evidence that counts once (`ReconciliationRecord`). A reference proves one invocation of a tenant and no other. What
  contradicts a stored end is kept and changes nothing.
- A store for SQLite, PostgreSQL, MySQL and MariaDB, with its two tables (`DatabaseCheckpoints`). A row says who asked
  for what, when each state was reached, and what proves the end. It never holds the arguments, the result or the text
  of a failure. It needs `kariricode/database`, which is optional.
- An event for each failure that the library caught, without its text (`InvocationDisrupted`). It goes to a listener of
  yours, for example an event dispatcher.
- Limits for the time of an effect, for how long a worker keeps an invocation, and for how often recovery asks
  (`InvocationLimits`).
- Exceptions with the codes `AIA_5800` to `AIA_5802`, for what somebody has to correct: a limit out of its range, an
  open transaction, and a damaged row.

Three requirements of [KC-AI-011](docs/spec/KC-AI-011.md) are not part of it: the approval of a second person, a budget,
and messages for other systems.
