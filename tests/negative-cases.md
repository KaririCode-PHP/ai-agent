# Required negative cases

The schema checks are executable development-time counterexamples; the runtime
and cross-application tests remain acceptance requirements. No test in this
draft simulates a successful external provider call.

| ID | Boundary | Condition | Expected outcome |
| --- | --- | --- | --- |
| NEG-03 | Tenant | Model or external record changes authenticated tenant | Reject before tool, storage or retrieval |
| NEG-04 | Idempotency | Same key, different canonical request hash | Reject; no external dispatch |
| NEG-05 | State | Unknown transitions directly to running or a terminal state | Deny until valid, scoped reconciliation |
| NEG-06 | Reconciliation shape | Confirmed success or absence has missing or null evidence | JSON Schema rejection |
| NEG-08 | Strict shape | Numeric string or fraction supplied as a fence or revision, including a value rounded to an integer by binary floating-point; non-finite numeric input | Exact numeric validation; reject malformed input |
| NEG-10 | Evidence | Unverified citation attempts to approve an agent outcome | Deny required proof; no completion |
| AGENT-NEG-11 | Authorization | Actor, action, resource, tool or expiry omitted | JSON Schema rejection |
| AGENT-NEG-12 | Request identity | Truncated, overlong, uppercase or whitespace-contaminated SHA-256 digest (including a terminal linefeed); malformed timestamp | JSON Schema rejection |
| AGENT-NEG-13 | Concurrency | Stale revision or cooperative fence | Reject commit, preserve state |
| AGENT-NEG-14 | Cancellation | Caller cancels after uncertain external dispatch | Preserve unknown state; no blind retry |
| AGENT-NEG-15 | Reconciliation | Unknown escalation releases ceiling, or model usage lacks accounting status | JSON Schema rejection |
| AGENT-NEG-16 | Reconciliation | Evidence refers to unrelated tenant, attempt, target or correlation | Reject; unchanged state |
| AGENT-NEG-17 | Reconciliation | Model usage ceiling released with estimated or unknown accounting | JSON Schema rejection |
| AGENT-NEG-18 | Authorization | Approval exists but binding has expired, changed or been revoked | Reject before effect |
| AGENT-NEG-19 | Reconciliation | Confirmed absence treated as implicit authorization to resend | Reject automatic resend |
| AGENT-NEG-20 | Strict shape | Unpaired Unicode surrogate in key or value | Reject before draft schema validation |
