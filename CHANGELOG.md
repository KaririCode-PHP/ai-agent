# Changelog

Every release and what changed in it. Versions follow Semantic Versioning. Before 1.0.0 a minor release can change a
public type, and its section says how to upgrade.

## [0.1.0] - unreleased

The first release.

### Added

- `InvocationExecutor::execute()` runs an effect that a model proposed at most once. The approval is bound to the
  authenticated person, the tenant, the target, the digest of the arguments and an expiry. Just before the effect all of
  that is compared again, and the policy of the application is asked again. The effect gets the arguments that were
  approved, and a deadline.
- The caller learns the state, the reason, whether the store holds it, and what the effect returned. A refusal or a
  failure before the effect ends the invocation. An effect that throws or does not know leaves it `unknown`.
- A store for SQLite, PostgreSQL, MySQL and MariaDB keeps one row for each invocation and lets one worker claim its
  dispatch. It needs `kariricode/database`, which is optional.
- The same request under the same key gets the state of the invocation that holds the key. Another request under that key
  is a conflict, and so is an invocation id or an attempt id that is used.
- `InvocationExecutor::recover()` finds what a dead process left. What was not sent ends as `cancelled_local`. About the
  rest it asks the `ReconciliationAuthority` of the application, again and again with longer and longer waits, and it
  never runs the effect.
- `InvocationLimits` says how long an effect may take, how long a worker keeps an invocation, and how often recovery
  asks for evidence before the invocation waits for a person.
- A row holds what another process needs to go on after a crash, the time of each state, and a reference to what proves
  the end. It never holds the arguments, the result of the effect or the text of a failure.
- An outcome that nobody knows stays `unknown` until evidence ends it. Evidence that comes later is kept and changes no
  end, also when it says the opposite. A reference proves one invocation of a tenant and no other.
