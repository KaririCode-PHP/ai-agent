# Security Policy

This repository contains proposed design, verification material and an internal lifecycle policy, not a released
runtime implementation. Report weaknesses in the official specifications privately
through [GitHub security advisories](https://github.com/KaririCode-PHP/ai-agent/security/advisories/new)
or [security@kariricode.org](mailto:security@kariricode.org).
Do not submit credentials, customer information, or production dumps.

Application teams are responsible for their integration and operations. This
policy is not an additional warranty, a service-level commitment, incident
response for third-party systems, or permission to test any system. It does
not change the applicable license or legal obligations.

No runtime version is supported yet. No ASVS level is declared; a draft schema
is not certification. Runtime releases require independent evidence, the
official security gate and the release-admission process.

## What the library decides

It reads the person and the tenant from the authenticated context, compares an invocation with them just before the
effect, and asks the policy of the application again. A failure of the policy, the clock or the claim refuses.

It does not authenticate anybody, decide a permission, ask a provider whether an effect happened, or encrypt what it
stores. The application does that.
