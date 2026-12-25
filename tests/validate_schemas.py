#!/usr/bin/env python3
"""Validate JSON Schema shape and synthetic fixtures, not runtime behavior."""

from __future__ import annotations

import hashlib
import json
from decimal import Decimal, InvalidOperation
from math import isfinite
from importlib.metadata import version
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker
from jsonschema.exceptions import ValidationError

ROOT = Path(__file__).resolve().parent.parent
FIXTURES = ROOT / "tests" / "fixtures"


def finite_number(value: str) -> int | Decimal:
    # Preserve exact numeric values until schema validation; do not let binary
    # rounding move a fraction onto a valid integer or conceal a range violation.
    try:
        number = Decimal(value)
    except InvalidOperation as error:
        raise ValueError("JSON number outside supported decimal representation") from error
    if not isfinite(float(number)):
        raise ValueError("JSON number outside supported finite representation")
    # Draft 2020-12 accepts mathematically integral decimal/exponent values.
    return int(number) if number == number.to_integral_value() else number


def require_utf8_strings(payload: object) -> None:
    # JSON decoders may preserve isolated UTF-16 surrogate escapes.
    # Such strings cannot participate in canonical UTF-8 JSON.
    pending = [payload]
    while pending:
        item = pending.pop()
        if isinstance(item, str):
            try:
                item.encode("utf-8")
            except UnicodeEncodeError as error:
                raise ValueError("Invalid Unicode scalar in JSON string") from error
        elif isinstance(item, dict):
            pending.extend(item.keys())
            pending.extend(item.values())
        elif isinstance(item, list):
            pending.extend(item)


def strict_json(raw: str) -> dict:
    def reject_duplicates(pairs: list[tuple[str, object]]) -> dict:
        result: dict = {}
        for key, value in pairs:
            if key in result:
                raise ValueError(f"Duplicate JSON key: {key}")
            result[key] = value
        return result

    def reject_non_json_number(value: str) -> None:
        raise ValueError(f"Non-JSON number: {value}")

    payload = json.loads(
        raw,
        object_pairs_hook=reject_duplicates,
        parse_constant=reject_non_json_number,
        parse_float=finite_number,
    )
    require_utf8_strings(payload)
    return payload


def load(path: Path) -> dict:
    return strict_json(path.read_text(encoding="utf-8"))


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
    # Insert exact source tokens, never rounded Python float literals.
    numeric_cases = (
        ("invocation", "fencing_token", "15.0000000000000001"),
        ("invocation", "revision", "-1e-999"),
        ("invocation", "revision", "1e-999"),
        ("reconciliation", "fencing_token", "14.9999999999999999"),
    )
    for name, field, token in numeric_cases:
        raw = json.dumps(dict(fixtures[name], **{field: "__numeric_token__"}))
        payload = strict_json(raw.replace('"__numeric_token__"', token))
        rejected(validators[name], f"NEG-08 {name} {field} {token}", payload)

    for token in ("15.0", "15e0"):
        raw = json.dumps(dict(invocation, fencing_token="__numeric_token__"))
        validators["invocation"].validate(
            strict_json(raw.replace('"__numeric_token__"', token))
        )

    for raw in ('{"revision":NaN}', '{"revision":1e999}', '{"revision":-1e999}',
                '{"revision":1,"revision":2}'):
        try:
            strict_json(raw)
        except ValueError:
            continue
        raise AssertionError(f"Malformed numeric fixture accepted: {raw}")

    unicode_cases = [
        ("root-string", r'"\ud800"'),
        ("object-key", r'{"\ud800":1}'),
        ("array-string", r'["\udfff"]'),
        ("nested-string", r'{"nested":{"x":["\udfff"]}}'),
    ]
    unicode_fields = {
        'invocation': ('tenant_id', 'actor_id', 'resource', 'idempotency_key'),
        'reconciliation': ('target_id', 'evidence_ref', 'notes'),
    }
    for name, names in unicode_fields.items():
        for field in names:
            for token in (r"\ud800", r"\udfff", r"x\ud800y"):
                raw = json.dumps(dict(fixtures[name], **{field: "__unicode_token__"}))
                unicode_cases.append((
                    f"{name}/{field}/{token}",
                    raw.replace("__unicode_token__", token),
                ))
    for label, raw in unicode_cases:
        try:
            strict_json(raw)
        except ValueError:
            continue
        raise AssertionError(f"AGENT-NEG-20 malformed Unicode accepted: {label}")
    # A valid supplementary code point must survive both representations.
    for raw, expected in (
        ('"𝄞"', "𝄞"),
        (r'"\ud834\udd1e"', "𝄞"),
        (r'{"\ud834\udd1e":"𝄞"}', {"𝄞": "𝄞"}),
    ):
        if strict_json(raw) != expected:
            raise AssertionError("Valid supplementary code point did not survive")
    print(f"PASS: {len(unicode_cases)} Unicode counterexamples, 3 valid controls")

    print("PASS: four exact numeric counterexamples, two integral controls, four parser controls")
    total = len(invocation_cases) + len(recon_cases)
    print(f"PASS: {total} structural counterexamples rejected")
    print(f"Tool: jsonschema {version('jsonschema')}")
    print("Runtime semantics: NOT_RUN; no admission or conformity claim.")


if __name__ == "__main__":
    main()
