# Guidance for agents

Read [CONTRIBUTING.md](CONTRIBUTING.md) first: the setup, the gates and the rules are there. Then read
[KC-AI-011](docs/spec/KC-AI-011.md), [Life of an invocation](docs/architecture/INVOCATION_LIFECYCLE.md) and the
decisions in `docs/adr/`.

- The rules come from [KaririCode Specification 4.12.0](https://github.com/KaririCode-PHP/specification/tree/v4.12.0).
  When this repository and the specification disagree, say so instead of choosing one.
- Validate on PHP 8.4 and 8.5, with the DevKit release that `.github/workflows/ci.yml` pins. Do not lower a threshold,
  add a baseline or leave out a path to make a gate pass.
- Look for a component of KaririCode before you write a mechanism. A new runtime dependency needs a decision record.
- A change of the store or of the executor is not finished before the integration tests passed on every database that
  the README names. Never connect them to a server that you did not start: they drop the tables.
- Say what you ran and what you did not run. A green CI is not a release: a maintainer approves the levels of ARFA
  and ASVS, signs the tag and publishes.
- Everything in this repository is in English. Commits follow Conventional Commits.
