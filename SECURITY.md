# Security Policy: kariricode/ai-agent

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, level 2 (`extra.kariricode.asvs` in
`composer.json`), with three requirements of level 3: for a right that is taken away while a request runs (V8.3.2), for
an agent that has no rights of its own (V8.3.3), and for two workers at one moment (V15.4.2). KaririCode Specification
V4.12.0 §12, §20–§24 and §32.

## Policy boundaries

This policy covers official KaririCode releases and this repository's published material. An upstream flaw is in scope
even if it was first found in an application. Use invented data in reports. Do not send credentials, customer data or
production dumps.

Application teams check their integrations and operate their own deployments. This policy does not offer incident
response for third-party systems, a fixed service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under applicable law. This policy is not permission to
test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected version and a minimal
reproduction. Do not open a public issue for a vulnerability.

A model that proposes something foolish is no vulnerability of this library. An effect that runs without the yes of your
policy, with other arguments than the approved ones, or a second time under one key is one. So is a stored end that is
not true.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime dependency or in the tools that build a
release is corrected within these calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is acknowledged within 7 days and
triaged within 14, in private, and disclosure is coordinated. A stricter deadline of another policy comes first. An
exception records its reason, the mitigation, an owner and an expiry date.

Without a vulnerability, a runtime dependency and a tool that builds a release are updated with the next release, at the
latest after 180 days.

## Supported Versions

| Version | Status |
|---|---|
| 0.1.x | Supported. Experimental: a correction may change the API |

## Threat Model

The library stands between a proposal that nobody can trust and an effect that nobody can take back. It protects two
rules. An effect runs only when the person who asks may have it at that moment, with the arguments that were approved.
And it runs at most once under one key, also when a process dies.

Trusted are the code of the application with its policy, its effect and its authority, the identity in the context, the
clocks of the workers, and the database with its administrator. Not trusted are the proposal, because a model wrote it,
and every text that the model read. What a provider answers counts only as what your effect or your authority makes of
it.

```text
model ─► proposal ─► your application ─► key, ids, expiry         not trusted: the action, the resource, the arguments
                            │
verified login ─► person and tenant in the context
                            │
                            │  1. store the request under its key         unique in the tenant
                            │  2. compare, and ask your policy            a no or a failure ends it here
                            │  3. store the approval
                            │  4. claim the dispatch                      one UPDATE, one winner
                            │  5. do 2 again                              a no or a failure ends it here too
                            ▼
                       your effect ─► provider                            the approved arguments, and a deadline
                            │
                            │  6. store how it ended, or that nobody knows
                            ▼
scheduler ─► recover() ─► your authority ─► provider: did it happen?      never runs the effect
```

| Threat | Control in this package | What remains with you | ASVS 5.0 |
|---|---|---|---|
| A model, or a text that it read, names another person or another tenant | Both come from the identity in the context and from nowhere else. No argument, no id and no key changes them | Put the right identity into the context, with the tenant in its claim `tenant_id`. Let your policy compare the resource with that tenant: the library does not know whose invoice 42 is | V8.3.1, V8.4.1 |
| An agent does what the person behind it may not do | The agent has no rights of its own. Your policy gets the person and the whole proposal, and without its yes nothing is sent. A no ends the invocation for good | Decide with the resource and the arguments, and not only with the name of the action | V8.2.1, V8.2.2, V8.3.3 |
| A right that is taken away while the request runs | The policy is asked again after the last write, the claim. After its answer the person, the tenant and the time are compared once more, and then the effect starts | Let the policy read the rights of now. One that ends after that answer is not seen any more | V8.3.2 |
| The arguments change after the approval | The library copies them, computes their digest itself, and gives the same copy to the policy and to the effect | Use the arguments that your effect receives, and no others | V1.2.3, V11.2.1, V11.2.3, V11.4.1, V11.4.3, V15.4.2 |
| One payment runs twice: two clicks, a queue that delivers again, two workers | The request is stored first, under a key that is unique in the tenant. The claim is one `UPDATE` that names what the worker saw, so one worker wins. Everybody else gets the state | [Choose the key](README.md#choose-the-key) from what may happen once. Give it to the provider too, if it accepts one | V2.3.4, V15.4.2 |
| A process dies, or the provider or the database does not answer | The claim is stored before the effect starts. What no worker had claimed ends as cancelled. Everything else is unknown until evidence ends it, also when the process died just before the effect, and recovery never runs the effect | Call `recover()` from a scheduler, and write an authority that asks the provider | V2.3.3, V16.5.2 |
| A worker that was too slow writes an old truth, or one that took over guesses | Each step of a worker names the revision and the fence that it saw. A worker that lost the invocation takes no step any more, and one that took it over can only say that nobody knows. Evidence counts whoever brings it, and its write locks the row first | Keep the clocks of all workers together. The [limits](README.md#limits) say how far they may differ | V2.3.1 |
| Evidence that belongs to something else | A reference proves one invocation of one tenant. What contradicts a stored end is kept for a person, reported, and changes nothing | Compare what the provider says with the tenant, the target and the attempt. Say "it did not happen" only when it cannot happen any more | V2.2.3 |
| A row that somebody or something changed | A hash over what was approved is checked each time that the row is read. A row that does not fit is an exception and never an answer | The hash has no secret and does not cover the state. Whoever may write to the table can still deceive the library | V1.4.2, V2.2.3 |
| Somebody uses up the key of a payment, so that nobody else can have it | A key is unique in its tenant, so another tenant cannot do it. A conflict does not say what has the key | Ask your policy before the call too, as [Choose the key](README.md#choose-the-key) says. Take no key from a person or a model | V8.4.1 |
| SQL injection | The names in a statement are constants, and every value is a bound parameter. The library reads, inserts and updates, and it deletes nothing | The same in your effect and in your policy. Give the login of the application no other right | V1.2.4, V13.2.2 |
| Two ids that a database takes for one, because it cuts them or does not see upper and lower case | Each value has a form and a length, and another one is refused before anything is stored. Keys are compared by their SHA-256, and names byte by byte | Nothing | V2.2.1, V15.3.5 |
| Private data in the tables, in an event or in a log | A row has the ids, the person, the tenant, the target and a digest, and never the arguments, the result or the text of a failure. An event has the class of an exception and not its text | `$answer->failure` is the exception itself. Show it to no person and to no model. Put nothing private into an id, a resource or a reference. The digest of a short text can be guessed. [Delete old rows](docs/adr/ADR-002-one-attempt-per-invocation.md#how-long-and-how-to-delete) | V16.2.5 |
| A failure that lets an effect through, or that nobody sees | When the context, the policy, the clock or the store fails before the effect, it does not run. Each failure that was caught is an event | Give the executor a listener. Without one nobody sees a failure of recovery | V16.3.4, V16.5.3 |
| An unknown outcome that is asked about for ever, or forgotten | Recovery asks 14 times by default, with a growing wait, and then leaves the invocation to a person | Look for these invocations with [one statement](docs/architecture/INVOCATION_LIFECYCLE.md#recovery) | V2.3.2 |

These are outside of what the library can do:

- **Instructions inside a text.** A letter can tell the model to pay another invoice, one that this person may pay too.
  Then your policy says yes, and the library runs it. Show the person the target and the arguments, and let them confirm
  what cannot be undone. The approval of a second person is not a part of 0.1.0.
- **An effect that does not stop.** The deadline is a time that your effect gets. Nothing interrupts it.
- **A provider that cannot be asked.** An outcome that is unknown there stays unknown here, until a person finds it out.
- **How often somebody asks.** Each request is a row, also one that is denied. Limit how often one person may ask.
- **A log.** The library writes none, and not every refusal leaves a row: a request without a person, a conflict, and what
  your policy refuses before anything is stored leave none. The answer says why. Record each refusal yourself, without
  the arguments (V16.3.2).

### One receipt for two invocations

A reference belongs to the first invocation that it was used for, and recovery refuses to use it again. One case
remains. An effect returns an id that another invocation has already: as the evidence that ended it, or because its own
effect returned the same one. The library stores the second end too. That effect did happen, and an end that is lost
could lead to a second payment. But one of the two has a receipt that is not its own.

This statement finds such pairs. Run it once a day, for example:

```sql
SELECT one.tenant_id, one.reference, one.invocation_id, other.invocation_id AS other_invocation_id
FROM kc_ai_agent_checkpoint AS one
JOIN kc_ai_agent_checkpoint AS other
    ON other.tenant_key = one.tenant_key
    AND other.reference_key = one.reference_key
    AND other.invocation_key > one.invocation_key;
```

Ask the provider for both payments. When one of them was ended by evidence, the reference is in `kc_ai_agent_evidence`
with its `invocation_key`. Doubt that one first: your authority took the payment of the other one for it. A stored end
does not change. When its payment did not happen, correct the authority, and start a new invocation with a new key.

## ASVS 5.0

The controls above map to these tests. A conformance test checks that each of them exists, and that every requirement in
the last column above is here.

| Requirement | Control | Tests |
|---|---|---|
| V1.2.3 | JSON from an encoder | `InvocationProposalTest::aQuotationMarkStaysInItsText` |
| V1.2.4 | Constant names, bound values | `DatabaseCheckpointsTest::aTextThatLooksLikeSqlIsAValue` |
| V1.4.2 | Numbers with bounds | `InvocationLimitsTest::refusesWhatIsOutOfRange`, `DatabaseCheckpointsTest::theTableHoldsNoRevisionThatCannotGrow` |
| V2.2.1 | The form of ids, texts, arguments and references | `InvocationIdentityTest::refusesAnIdOfAnotherForm`, `InvocationTargetTest::refusesATextOfAnotherForm`, `InvocationProposalTest::refusesWhatJsonDoesNotHoldWithoutAChange`, `AuthorizationBindingTest::refusesWhoeverIsNotAPersonOfATenant`, `ReconciliationRecordTest::withoutAReferenceThereIsNoEvidence`, `EffectOutcomeTest::leavesOutAReferenceThatTheStoreCannotKeep` |
| V2.2.3 | Values that belong together: rows, requests and evidence | `DatabaseCheckpointsTest::aRowThatSomebodyChangedIsRefused`, `StoredCheckpointTest::refusesARowThatItDidNotWrite`, `ExecutionTest::aDamagedRecordUnderTheKeyIsNotAnAnswer`, `EvidenceTest::aReferenceBelongsToTheFirstInvocation`, `EvidenceTest::evidenceForAnotherRequestOrForNothingEndsNothing`, `EvidenceTest::evidenceChangesNoEndButIsKept`, `EvidenceTest::anEffectThatHappenedIsStoredEvenWhenItsIdIsUsed` |
| V2.3.1 | The order of the states, and who may change them | `InvocationStateTest::allowsEveryChangeThatIsDocumentedAndNoOther`, `DatabaseCheckpointsTest::whatIsNotAuthorizedCannotBeClaimed`, `DatabaseCheckpointsTest::aFinalStateNeverChanges`, `DatabaseCheckpointsTest::onlyTheWorkerThatHoldsAnInvocationChangesIt`, `DispatchOwnershipTest::aClaimantThatLostTheDispatchWritesNothing`, `DispatchOwnershipTest::aWorkerThatTookOverCannotSayHowTheDispatchEnded`, `EvidenceTest::evidenceSaysNothingAboutWhatIsNotUnknownYet` |
| V2.3.2 | How long an effect may take, and how often recovery asks | `RecoveryTest::itStopsToAskAfterTheLastPass`, `ExecutionTest::aClaimThatTookTheTimeOfTheEffectPreventsIt`, `InvocationLimitsTest::refusesWhatIsOutOfRange` |
| V2.3.3, V16.5.2 | A process, a provider or a database that fails at any step | `CrashTest::theRecordEndsWithTheTruthAndNothingIsPaidTwice`, `ExecutionTest::aStoreThatStaysAwayPreventsTheEffect`, `ExecutionTest::theCallerLearnsWhatHappenedAlsoWhenTheStoreDoesNot`, `EvidenceTest::evidenceThatCannotBeKeptEndsNothing`, `RecoveryTest::aFailureOfTheAuthorityStopsNoOtherInvocation`, `RecoveryTest::aStoreThatFailsIsNotAnEmptyOne` |
| V2.3.4, V15.4.2 | One effect for one key, with the arguments that were approved | `ExecutionTest::oneOfManyProcessesPays`, `ExecutionTest::aRequestThatComesAgainGetsTheStateAndRunsNothing`, `ExecutionTest::theEffectGetsWhatWasApprovedWhateverChangesMeanwhile`, `InvocationProposalTest::nobodyChangesTheArgumentsThroughAReference`, `DatabaseCheckpointsTest::aDispatchIsClaimedOnce`, `RaceTest::oneWorkerStoresTheRequest`, `EvidenceTest::aReferenceProvesOneInvocationWheneverTheSecondWorkerComes` |
| V8.2.1, V8.2.2, V8.3.3 | Your policy decides about the person, with the arguments | `ExecutionTest::thePolicyJudgesThePersonAndTheArgumentsTwice`, `ExecutionTest::aRefusalOfThePolicyIsFinal` |
| V8.3.1 | The person and the tenant come from the context | `AuthorizationBindingTest::takesThePersonAndTheTenantFromTheIdentityAndTheRestFromTheProposal`, `ExecutionTest::withoutAPersonOfATenantNothingIsStored` |
| V8.3.2 | A right that ends while the request runs | `ExecutionTest::aRightThatIsTakenAwayDuringTheClaimPreventsTheEffect`, `ExecutionTest::aChangeAtAnyMomentBeforeTheEffectPreventsIt` |
| V8.4.1 | Nothing of one tenant reaches another one | `DatabaseCheckpointsTest::anotherTenantHasInvocationsOfItsOwn`, `ReplayTest::aTenantDoesNotUseUpTheIdsOfAnotherOne`, `EvidenceTest::evidenceEndsOneInvocationAndNoOther`, `EvidenceTest::anotherTenantCanHaveTheSameReference`, `ExecutionTest::aRequestThatWasDeniedKeepsItsKey`, `RetentionTest::oneTenantCanBeDeletedAlone` |
| V11.2.1, V11.2.3, V11.4.1, V11.4.3 | SHA-256 of PHP, with 128 bits against collisions | `StoredCheckpointTest::theHashOfAStoredRowIsTheSameInEveryVersion`, `InvocationProposalTest::keepsTheArgumentsAsTheyAreAndTheDigestOfTheirCanonicalJson` |
| V13.2.2 | Three rights on two tables are enough | `StructureTest::theStoreReadsInsertsAndUpdatesAndNothingElse` |
| V15.3.5 | Exact comparisons | `AuthorizationBindingTest::aNameThatLooksLikeANumberIsComparedAsText` |
| V16.2.5 | What a row and an event hold | `ExecutionTest::whatTheEffectGetsReturnsOrThrowsIsNeitherStoredNorReported` |
| V16.3.4 | An event for each failure | `ExecutionTest::theAnswerHasTheFirstFailureAndEachOneIsReported`, `RecoveryTest::aFailureOfTheAuthorityStopsNoOtherInvocation`, `RecoveryTest::evidenceThatContradictsAnEndIsReportedAndChangesNothing` |
| V16.5.3 | A failure before the effect prevents it | `ExecutionTest::aContextThatFailsRefusesTheRequest`, `ExecutionTest::aPolicyThatFailsRefuses`, `ExecutionTest::aClockThatFailsPreventsTheEffect`, `ExecutionTest::aWriteWhoseAnswerIsLostPreventsTheEffect`, `ExecutionTest::aListenerThatFailsChangesNothing` |

The refusals among them are in the group `fail-closed`, which `composer security` runs on its own. The tests of the
store run on SQLite, and in CI also on PostgreSQL, MySQL and MariaDB.

### The other requirements of levels 1 and 2

Every requirement of levels 1 and 2 is in the table above or in this one. `AsvsMapTest` finds one that is missing or in
both.

| Requirements | Where they belong |
|---|---|
| V15.1.1, V15.1.2, V15.2.1 | In this document and in CI: [the times for a correction](#risk-based-remediation-targets), the inventory and the audits of the [supply chain](#supply-chain) |
| V1.1, V1.2.1, V1.2.2, V1.3.1, V1.3.3–V1.3.5 | Yours: how a text of a proposal is cleaned and escaped before a page, a header or an address shows it. The library gives it to your policy and your effect as it was proposed |
| V1.3.6, V13.1.1, V13.2.4, V13.2.5, V15.3.2 | Yours: which systems your effect and your authority may reach. The library uses the connection that you pass and opens none |
| V2.1, V2.2.2 | Yours: the rules for your own data, checked on the server. The rules of the library are in [KC-AI-011](docs/spec/KC-AI-011.md), and it relies on no check of a browser |
| V2.4.1 | Yours: how often one person may ask |
| V8.1, V8.2.3 | Yours: your policy. It gets every argument and decides about the whole request |
| V11.1 | Yours: the inventory and the life of your keys. The library has none, and SHA-256 is its only algorithm |
| V11.2.2 | In a release of the library: SHA-256 is fixed in the code and in the columns of the two tables. A release that exchanges it has to convert the stored rows too, because a key that is not found is a new request. The rows hold the ids as text, so it can. There is no key to replace and nothing to encrypt again |
| V11.5.1 | Yours: ids and keys that nobody should guess, from `random_bytes(16)` as in the examples. The library draws only the name of a worker, in the same way |
| V12.1.1, V12.1.2, V12.2, V12.3 | Yours: TLS in front of your application, to the database and to the provider |
| V13.2.1, V13.2.3, V13.3, V13.4 | Yours: the logins of your services and their rights, the store of your secrets, and the settings of your servers |
| V14.1, V14.2.1–V14.2.4 | Yours: which arguments are sensitive, and how long a row is kept |
| V15.1.3, V15.2.2 | Yours: the time of your effect, your policy and your authority. The library gives each effect a deadline and each round of recovery a limit, and cannot interrupt your code |
| V15.2.3 | Yours: install with `--no-dev`. The package brings neither its tests nor its tools |
| V15.3.1, V15.3.3, V15.3.4, V15.3.7 | Yours: the fields, the parameters and the caller's address in your own requests and responses |
| V16.1, V16.2.1–V16.2.4, V16.3.1–V16.3.3, V16.4, V16.5.1 | Yours: your log, and what a person sees of a failure. The library writes no log. The row of a request says who asked for what and how it ended |
| V1.2.5–V1.2.9, V1.3.2, V1.3.7–V1.3.11 | Not applicable: the library starts no program, runs no text as code, and builds no pattern, format, template, mail, LDAP, XPath, LaTeX, JNDI or memcache text from data |
| V1.4.1, V1.4.3 | Not applicable: PHP manages the memory |
| V1.5.1, V1.5.2 | Not applicable: it reads no XML and no serialized PHP value |
| V3, V14.3, V15.3.6 | Not applicable: it has no page, no cookie and no code for a browser |
| V4, V5 | Not applicable: it answers no HTTP request, and it takes, opens and serves no file |
| V6, V7, V9, V10, V12.1.3 | Not applicable: it has no account, password, session, access token, OAuth role or client certificate. Who asks comes from your authentication |
| V11.3, V11.4.2, V11.4.4, V11.6.1 | Not applicable: it encrypts and signs nothing, stores no password and derives no key |
| V17 | Not applicable: it has no WebRTC |

## Supply Chain

- Three packages are required, and they bring no other one. `kariricode/contract` has the interfaces of the identity and
  of the context, `kariricode/exception` the families of the exceptions, and `kariricode/serializer` writes the JSON
  behind a digest. `kariricode/database` (SQL) is suggested.
- The library opens no file and no network connection. Your effect, your policy and your authority do that.
- `composer.lock` and the lock of the tools (`devkit.lock`) are committed. The first is resolved from Packagist, with no
  path repository and no quality tool in `require-dev`.
- `composer security` validates the manifest, audits both locks for advisories, scans the tree for secrets and runs the
  tests of the refusals. CI audits both locks in every run, and an abandoned package fails there.
- `composer sbom` writes a CycloneDX 1.5 document with the runtime, the development packages and the tools
  (`kcode sbom`). CI writes it in every run too.
- The tools are pinned in `devkit.php`. CI installs the kcode release that `.github/workflows/ci.yml` names, after it
  checked the signature of its tag, its SHA-256 and its attestation. Every action is pinned by its full commit SHA, and
  every test database by the digest of its image.
- Release tags are signed by the maintainer (Specification V4.12.0 §32).

## Hardening checklist for applications

- Take the person and the claim `tenant_id` from a verified login, never from the body of a request or from a proposal.
- Make the key and the ids in your application, and ask your policy before the call too.
- Let the policy decide with the tenant, the resource and the arguments. Let it refuse an action that it does not know.
- Give the provider a timeout that ends before the deadline, and the key if it accepts one.
- Call a timeout unknown. A failure is only what the provider confirmed.
- Keep the clocks of all workers together, for example with NTP.
- Let the database confirm a write only when it is on the disk: `synchronous_commit=on` in PostgreSQL, and
  `innodb_flush_log_at_trx_commit=1` in MySQL and MariaDB. After a restored backup, or a failover to a replica that was
  behind, compare with the provider before requests run again.
- Call `recover()` once a minute, and raise an alarm when it did not run.
- Look at every `EndNotStored` and every `EvidenceRefused` on the same day. Look for the invocations that wait for a
  person, and for [one receipt for two invocations](#one-receipt-for-two-invocations).
- Give the login of the application the rights `SELECT`, `INSERT` and `UPDATE` on the two tables, and no other one. Let
  another login delete old rows (V13.2.2).
- Set `zend.exception_ignore_args=On` in production, because a trace can hold the arguments of the effect.
