#!/usr/bin/env python3
"""Validate JSON Schema shape and synthetic fixtures, not runtime behavior."""

from __future__ import annotations

import hashlib
import json
from importlib.metadata import version
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker
from jsonschema.exceptions import ValidationError

ROOT = Path(__file__).resolve().parent.parent
FIXTURES = ROOT / "tests" / "fixtures"


def load(path: Path) -> dict:
    def reject_duplicates(pairs: list[tuple[str, object]]) -> dict:
        result: dict = {}
        for key, value in pairs:
            if key in result:
                raise ValueError(f"Duplicate JSON key: {key}")
            result[key] = value
        return result

    def reject_non_json_number(value: str) -> None:
        raise ValueError(f"Non-JSON number: {value}")

    return json.loads(
        path.read_text(encoding="utf-8"),
        object_pairs_hook=reject_duplicates,
        parse_constant=reject_non_json_number,
    )


def fixture_digest(value: dict) -> str:
    # Fixture keys/values are ASCII strings: ordinary sorted JSON matches the
    # candidate canonical form in this restricted fixture, not general RFC 8785.
    if not all(
        isinstance(key, str)
        and isinstance(item, str)
        and key.isascii()
        and item.isascii()
        for key, item in value.items()
    ):
        raise ValueError("This fixture digest verifier accepts only ASCII strings.")
    encoded = json.dumps(value, sort_keys=True, separators=(",", ":")).encode("utf-8")
    return hashlib.sha256(encoded).hexdigest()


def rejected(validator: Draft202012Validator, label: str, payload: dict) -> None:
    try:
        validator.validate(payload)
    except ValidationError:
        return
    raise AssertionError(f"Invalid payload accepted: {label}")


def without(source: dict, key: str) -> dict:
    return {name: value for name, value in source.items() if name != key}


def main() -> None:
    formats = FormatChecker()
    if "date-time" not in formats.checkers:
        raise RuntimeError("A date-time format checker is mandatory.")

    validators = {}
    fixtures = {}
    for name in ("invocation", "reconciliation"):
        schema = load(ROOT / "schemas" / f"{name}.json")
        Draft202012Validator.check_schema(schema)
        validator = Draft202012Validator(schema, format_checker=formats)
        fixture = load(FIXTURES / f"{name}.example.json")
        validator.validate(fixture)
        validators[name] = validator
        fixtures[name] = fixture
        print(f"PASS: {name} schema and positive fixture")

    invocation = fixtures["invocation"]
    reconciliation = fixtures["reconciliation"]
    arguments = load(FIXTURES / "invocation.arguments.json")
    request = load(FIXTURES / "invocation.request.json")
    if fixture_digest(arguments) != invocation["arguments_digest"]:
        raise AssertionError("Argument digest mismatch.")
    if request["arguments_digest"] != invocation["arguments_digest"]:
        raise AssertionError("Request/argument digest mismatch.")
    if any(invocation[key] != value for key, value in request.items()):
        raise AssertionError("Request identity does not match invocation record.")
    if fixture_digest(request) != invocation["request_hash"]:
        raise AssertionError("Request digest mismatch.")
    print("PASS: complete SHA-256 fixture digest linkage")

    invocation_cases = {
        f"AGENT-NEG-11 missing {key}": without(invocation, key)
        for key in ("actor_id", "tenant_id", "action", "resource", "tool", "expires_at")
    }
    invocation_cases.update(
        {
            "NEG-08 numeric string fence": dict(invocation, fencing_token="15"),
            "NEG-08 zero fence": dict(invocation, fencing_token=0),
            "NEG-08 fractional fence": dict(invocation, fencing_token=1.5),
            "AGENT-NEG-12 truncated digest": dict(invocation, request_hash="deadbeef"),
            "AGENT-NEG-12 malformed argument digest": dict(
                invocation, arguments_digest="z" * 64
            ),
            "AGENT-NEG-12 invalid expiry": dict(invocation, expires_at="not-a-timestamp"),
            "AGENT-NEG-12 invalid creation date": dict(
                invocation, created_at="2026-02-30T10:15:00Z"
            ),
            "AGENT-NEG-12 unknown record field": dict(invocation, undocumented_field=True),
            "AGENT-NEG-12 invalid state": dict(invocation, state="completed"),
            "AGENT-NEG-12 negative revision": dict(invocation, revision=-1),
            "AGENT-NEG-12 duplicate scope": dict(
                invocation, principal_scope=["read", "read"]
            ),
        }
    )
    for field in ("request_hash", "arguments_digest"):
        digest = invocation[field]
        for label, invalid in {
            "trailing linefeed": digest + "\n",
            "trailing CRLF": digest + "\r\n",
            "leading space": " " + digest,
            "trailing space": digest + " ",
            "upper-case": "A" * 64,
            "short": digest[:-1],
            "long": digest + "a",
        }.items():
            invocation_cases[f"AGENT-NEG-12 {field} {label}"] = dict(
                invocation, **{field: invalid}
            )

    recon_cases = {
        "NEG-06 success missing evidence": without(reconciliation, "evidence_ref"),
        "NEG-06 success null evidence": dict(reconciliation, evidence_ref=None),
        "NEG-06 absence missing evidence": without(
            dict(reconciliation, resolved_state="confirmed_absent"), "evidence_ref"
        ),
        "NEG-06 absence null evidence": dict(
            reconciliation, resolved_state="confirmed_absent", evidence_ref=None
        ),
        "NEG-06 empty evidence": dict(reconciliation, evidence_ref=""),
        "AGENT-NEG-15 unresolved ceiling release": dict(
            reconciliation, resolved_state="still_unknown_escalated", ceiling_released=True
        ),
        "AGENT-NEG-15 missing model accounting": dict(
            reconciliation, target_type="model_usage"
        ),
        "AGENT-NEG-17 estimated charge release": dict(
            reconciliation,
            target_type="model_usage",
            ceiling_released=True,
            accounting_status="estimated",
        ),
        "AGENT-NEG-17 unknown charge release": dict(
            reconciliation,
            target_type="model_usage",
            ceiling_released=True,
            accounting_status="unknown",
        ),
        "AGENT-NEG-15 invalid prior state": dict(reconciliation, previous_state="running"),
    }

    validators["invocation"].validate(dict(invocation, fencing_token=None))
    validators["reconciliation"].validate(
        dict(
            reconciliation,
            resolved_state="still_unknown_escalated",
            evidence_ref=None,
            ceiling_released=False,
        )
    )
    validators["reconciliation"].validate(
        dict(
            reconciliation,
            target_type="model_usage",
            resolved_state="confirmed_succeeded",
            accounting_status="authoritative",
            ceiling_released=True,
        )
    )
    print("PASS: three additional positive schema cases")

    for label, payload in invocation_cases.items():
        rejected(validators["invocation"], label, payload)
    for label, payload in recon_cases.items():
        rejected(validators["reconciliation"], label, payload)
    total = len(invocation_cases) + len(recon_cases)
    print(f"PASS: {total} structural counterexamples rejected")
    print(f"Tool: jsonschema {version('jsonschema')}")
    print("Runtime semantics: NOT_RUN; no admission or conformity claim.")


if __name__ == "__main__":
    main()
