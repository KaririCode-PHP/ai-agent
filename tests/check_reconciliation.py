"""KC-AI-011 R05/R07/R08/R10. Synthetic fenced tool attempt, no external effects."""

from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
from pathlib import Path
import sqlite3
from tempfile import TemporaryDirectory
from threading import Barrier

from jsonschema import Draft202012Validator, FormatChecker
from validate_schemas import FIXTURES, ROOT, load

# These are independent synthetic dispatch and resolver records. Never
# infer the tool-call ID from an invocation ID or from the received report.
TARGET = "call_synthetic_001"
PROOFS = {
    "ev_synthetic_001": ("tenant_alpha", TARGET, "att_synthetic_001", "confirmed_succeeded"),
    "ev_absent": ("tenant_alpha", TARGET, "att_synthetic_001", "confirmed_absent"),
    "ev_beta": ("tenant_beta", TARGET, "att_synthetic_001", "confirmed_succeeded"),
}
RESULT = {
    "confirmed_succeeded": "succeeded",
    "confirmed_absent": "failed",
    "still_unknown_escalated": "unknown",
}


def apply(path, report, revision, barrier=None):
    """Single conditional write. Only the ledger can touch the reservation."""
    outcome = report["resolved_state"]
    if report["target_type"] != "tool_call" or report["ceiling_released"]:
        return False
    if outcome != "still_unknown_escalated" and (
        report["resolution_method"] != "provider_lookup"
        or PROOFS.get(report.get("evidence_ref")) != (
            report["tenant_id"], report["target_id"], report["attempt_id"], outcome
        )
    ):
        return False
    if type(report.get("fencing_token")) is not int or type(revision) is not int:
        return False
    with closing(sqlite3.connect(path)) as db, db:
        if barrier is not None:
            barrier.wait(timeout=5)
        updated = db.execute("""
            UPDATE attempt SET state=:next, revision=revision+1
            WHERE tenant=:tenant_id AND correlation=:correlation_id
              AND target=:target_id AND idem=:idempotency_key
              AND attempt=:attempt_id AND fence=:fencing_token
              AND revision=:expected AND state='unknown'
              AND :previous_state='unknown'
              AND NOT EXISTS (
                  SELECT 1 FROM receipt WHERE tenant=:tenant_id
                  AND reconciliation=:reconciliation_id
              )
        """, dict(report, next=RESULT[outcome], expected=revision)).rowcount
        if updated != 1:
            return False
        # The conditional update and receipt share a transaction. Failed
        # attempts must neither consume the ID nor leave an advanced revision.
        db.execute("""INSERT INTO receipt VALUES (
            :tenant_id, :reconciliation_id, :attempt_id, :resolved_state, :revision
        )""", dict(report, revision=revision + 1))
        return True


def check(condition, label):
    if not condition:
        raise AssertionError(label)


def run(path):
    invocation = load(FIXTURES / "invocation.example.json")
    report = load(FIXTURES / "reconciliation.example.json")
    validator = Draft202012Validator(load(ROOT / "schemas/reconciliation.json"),
                                     format_checker=FormatChecker())
    validator.validate(report)
    revision = invocation["revision"]
    with closing(sqlite3.connect(path)) as db, db:
        db.execute("""CREATE TABLE receipt (
            tenant TEXT, reconciliation TEXT, attempt TEXT, outcome TEXT,
            revision INTEGER, PRIMARY KEY (tenant, reconciliation))""")
        db.execute("""CREATE TABLE attempt (
            tenant TEXT, correlation TEXT, target TEXT, idem TEXT, attempt TEXT,
            fence INTEGER, revision INTEGER, state TEXT, reserved INTEGER,
            PRIMARY KEY (tenant, idem))""")
        db.execute("""INSERT INTO attempt VALUES (
            :tenant_id, :correlation_id, :target, :idempotency_key, :attempt_id,
            :fencing_token, :revision, :state, 100)""", dict(invocation, target=TARGET))
    # A second tenant can independently use the same identifiers and fence.
    # Keep its row present so the SQL tenant predicate alone cannot pass this test.
    with closing(sqlite3.connect(path)) as db, db:
        db.execute("""INSERT INTO attempt SELECT 'tenant_beta', correlation, target, idem,
                      attempt, fence, revision, state, reserved FROM attempt""")
    foreign = dict(report, tenant_id="tenant_beta")
    inverse = dict(report, evidence_ref="ev_beta")
    for changed in (foreign, inverse):
        validator.validate(changed)
        check(not apply(path, changed, revision), "cross-tenant proof reuse")
    with closing(sqlite3.connect(path)) as db:
        check(db.execute("SELECT tenant, state, revision, reserved FROM attempt ORDER BY tenant").fetchall()
              == [("tenant_alpha", "unknown", revision, 100), ("tenant_beta", "unknown", revision, 100)],
              "both reservations unchanged")
        check(db.execute("SELECT COUNT(*) FROM receipt").fetchone() == (0,), "no foreign receipt")
    # A valid independent proof for either tenant must work. In particular,
    # refusing every beta dispatch cannot satisfy the negative controls above.
    beta = dict(foreign, evidence_ref="ev_beta", reconciliation_id="rec_escalated")
    validator.validate(beta)
    check(apply(path, beta, revision), "legitimate beta reconciliation")
    check(not apply(path, beta, revision + 1), "terminal beta replay")
    with closing(sqlite3.connect(path)) as db:
        check(db.execute("SELECT tenant, state, revision, reserved FROM attempt ORDER BY tenant").fetchall()
              == [("tenant_alpha", "unknown", revision, 100), ("tenant_beta", "succeeded", revision + 1, 100)],
              "beta transition leaves alpha reservation unchanged")
    for key, value in {
        "tenant_id": "other", "correlation_id": "other", "target_id": "other",
        "attempt_id": "other", "idempotency_key": "other", "target_type": "agent_run",
        "fencing_token": report["fencing_token"] - 1, "evidence_ref": "unknown",
        "resolved_state": "confirmed_absent", "ceiling_released": True,
        "resolution_method": "provider_billing_report",
    }.items():
        changed = dict(report, **{key: value})
        validator.validate(changed)
        check(not apply(path, changed, revision), key)
    escalation = dict(report, resolved_state="still_unknown_escalated", evidence_ref=None,
                      reconciliation_id="rec_escalated")
    validator.validate(escalation)
    with closing(sqlite3.connect(path)) as db, db:
        db.execute("""CREATE TRIGGER fail_receipt BEFORE INSERT ON receipt
                      BEGIN SELECT RAISE(ABORT, 'synthetic receipt failure'); END""")
    try:
        apply(path, escalation, revision)
    except sqlite3.IntegrityError as error:
        check(str(error) == "synthetic receipt failure", "expected receipt failure")
    else:
        raise AssertionError("missing receipt failure")
    with closing(sqlite3.connect(path)) as db, db:
        check(db.execute("SELECT revision FROM attempt WHERE tenant='tenant_alpha'").fetchone() == (revision,),
              "attempt update must roll back with the receipt")
        db.execute("DROP TRIGGER fail_receipt")
    check(apply(path, escalation, revision), "escalation")
    check(not apply(path, escalation, revision + 1), "replayed escalation")
    reused = dict(report, reconciliation_id=escalation["reconciliation_id"])
    check(not apply(path, reused, revision + 1), "conflicting receipt reuse")
    check(not apply(path, report, revision), "stale revision")
    with closing(sqlite3.connect(path)) as db:
        check(db.execute("SELECT state, reserved FROM attempt WHERE tenant='tenant_alpha'").fetchone()
              == ("unknown", 100), "preserve unknown across reopen")
    absent = dict(report, resolved_state="confirmed_absent", evidence_ref="ev_absent",
                  reconciliation_id="rec_absent")
    validator.validate(absent)
    barrier = Barrier(2)
    with ThreadPoolExecutor(max_workers=2) as pool:
        futures = [pool.submit(apply, path, item, revision + 1, barrier)
                   for item in (report, absent)]
        winners = [future.result() for future in futures]
    check(sum(winners) == 1, "one winner")
    check(not apply(path, report, revision + 2), "terminal replay")
    with closing(sqlite3.connect(path)) as db:
        check(db.execute("SELECT state, revision, reserved FROM attempt WHERE tenant='tenant_alpha'").fetchone()
              == ("succeeded" if winners[0] else "failed", revision + 2, 100),
              "winner and reservation")
        receipts = db.execute(
            "SELECT reconciliation, outcome, revision FROM receipt WHERE tenant='tenant_alpha' ORDER BY revision"
        ).fetchall()
        winner = report if winners[0] else absent
        check(receipts == [
            (escalation["reconciliation_id"], escalation["resolved_state"], revision + 1),
            (winner["reconciliation_id"], winner["resolved_state"], revision + 2),
        ], "only successful alpha transitions leave receipts")
        check(db.execute("SELECT state, revision, reserved FROM attempt WHERE tenant='tenant_beta'").fetchone()
              == ("succeeded", revision + 1, 100), "alpha transitions leave beta reservation unchanged")
        check(db.execute("SELECT reconciliation, outcome, revision FROM receipt WHERE tenant='tenant_beta'").fetchall()
              == [(beta["reconciliation_id"], beta["resolved_state"], revision + 1)],
              "same reconciliation ID is tenant-scoped")
    print("PASS bidirectional tenant proof isolation, legitimate tenant reconciliation, 11 mismatches, receipt rollback, escalation, stale revision, race and replay")


if __name__ == "__main__":
    with TemporaryDirectory() as directory:
        run(Path(directory) / "attempt.db")
