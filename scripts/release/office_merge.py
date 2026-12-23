#!/usr/bin/env python3
"""Verify MG10 three-way offline merge profiles and invariants."""

from __future__ import annotations

import argparse
import copy
import hashlib
import json
import sys
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
PROFILES_PATH = ROOT / "release" / "office-next" / "merge-profiles.json"

MISSING = object()


def digest(value: Any) -> str:
    payload = json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    return hashlib.sha256(payload).hexdigest()


def decide_merge(base: dict[str, Any], local: dict[str, Any], remote: dict[str, Any]) -> dict[str, Any]:
    """Pure 3-way merge over key maps. Never mutates B, L, or R and never uses device clocks."""
    b_snap = copy.deepcopy(base)
    l_snap = copy.deepcopy(local)
    r_snap = copy.deepcopy(remote)

    if l_snap == b_snap or l_snap == r_snap:
        return {"decision": "noop", "merged": copy.deepcopy(r_snap), "conflicts": []}

    keys = sorted(set(b_snap) | set(l_snap) | set(r_snap))
    merged: dict[str, Any] = {}
    conflicts: list[dict[str, str]] = []

    for key in keys:
        bv = b_snap.get(key, MISSING)
        lv = l_snap.get(key, MISSING)
        rv = r_snap.get(key, MISSING)

        if lv == rv:
            if lv is not MISSING:
                merged[key] = copy.deepcopy(lv)
        elif lv == bv:
            if rv is not MISSING:
                merged[key] = copy.deepcopy(rv)
        elif rv == bv:
            if lv is not MISSING:
                merged[key] = copy.deepcopy(lv)
        else:
            conflicts.append({"location": key, "reason": "overlap"})

    if conflicts:
        return {"decision": "conflict", "merged": None, "conflicts": conflicts}
    return {"decision": "merge", "merged": merged, "conflicts": []}


def commit_conditional(
    *,
    expected_remote_etag: str,
    current_remote_etag: str,
    has_write_access: bool,
    mode_matches: bool,
) -> tuple[int, str]:
    if not has_write_access:
        return 403, "access_revoked"
    if not mode_matches:
        return 409, "mode_changed"
    if expected_remote_etag != current_remote_etag:
        return 412, "stale_remote"
    return 200, "committed"


def build_vectors() -> list[dict[str, Any]]:
    return [
        {
            "id": "mg03-disjoint-merge",
            "profile": "rich-text@2",
            "base": {"p1": "alpha", "p2": "beta"},
            "local": {"p1": "alpha-local", "p2": "beta"},
            "remote": {"p1": "alpha", "p2": "beta-remote"},
            "expect": "merge",
        },
        {
            "id": "mg03-overlap-conflict",
            "profile": "rich-text@2",
            "base": {"p1": "alpha"},
            "local": {"p1": "alpha-local"},
            "remote": {"p1": "alpha-remote"},
            "expect": "conflict",
        },
        {
            "id": "mg04-workbook-disjoint",
            "profile": "workbook@2",
            "base": {"A1": 10, "B1": 20},
            "local": {"A1": 15, "B1": 20},
            "remote": {"A1": 10, "B1": 25},
            "expect": "merge",
        },
        {
            "id": "mg04-xlsx-noop",
            "profile": "xlsx@1",
            "base": {"A1": 10},
            "local": {"A1": 10},
            "remote": {"A1": 12},
            "expect": "noop",
        },
        {
            "id": "mg05-live-disjoint",
            "profile": "live@2",
            "base": {"block1": "v1", "block2": "v1"},
            "local": {"block1": "v2", "block2": "v1"},
            "remote": {"block1": "v1", "block2": "v2"},
            "expect": "merge",
        },
        {
            "id": "mg06-html-delete-vs-edit",
            "profile": "html-source@1",
            "base": {"h1": "title"},
            "local": {},
            "remote": {"h1": "title-updated"},
            "expect": "conflict",
        },
        {
            "id": "mg06-markdown-equal-delete",
            "profile": "markdown-source@1",
            "base": {"sec1": "old", "sec2": "keep"},
            "local": {"sec2": "keep"},
            "remote": {"sec2": "keep"},
            "expect": "noop",
        },
        {
            "id": "mg07-pdf-layer-merge",
            "profile": "pdf-layer@1",
            "base": {"annot1": "note"},
            "local": {"annot1": "note", "annot2": "local"},
            "remote": {"annot1": "note", "annot3": "remote"},
            "expect": "merge",
        },
        {
            "id": "mg08-file-tree-conflict",
            "profile": "file-tree@1",
            "base": {"dir/a.txt": "hash1"},
            "local": {"dir/a.txt": "hash2"},
            "remote": {"dir/a.txt": "hash3"},
            "expect": "conflict",
        },
    ]


def main() -> int:
    parser = argparse.ArgumentParser(description="Run MG10 offline merge verification.")
    parser.add_argument("--profile", default="all", help="Profile id (name@major) or 'all'")
    args = parser.parse_args()

    allowlist = json.loads(PROFILES_PATH.read_text(encoding="utf-8"))
    allowed_ids = {p["id"] for p in allowlist["profiles"]}

    if args.profile != "all" and args.profile not in allowed_ids:
        print(json.dumps({"ok": False, "error": f"unknown profile: {args.profile}"}))
        return 2

    vectors = [v for v in build_vectors() if args.profile == "all" or v["profile"] == args.profile]
    executed = 0
    unexpected_losses = 0
    changes: dict[str, int] = {"merge": 0, "conflict": 0, "noop": 0}
    results: list[dict[str, Any]] = []

    for vec in vectors:
        b_before, l_before, r_before = digest(vec["base"]), digest(vec["local"]), digest(vec["remote"])
        outcome = decide_merge(vec["base"], vec["local"], vec["remote"])
        b_after, l_after, r_after = digest(vec["base"]), digest(vec["local"]), digest(vec["remote"])
        immutable_ok = (b_before == b_after and l_before == l_after and r_before == r_after)
        matched = outcome["decision"] == vec["expect"] and immutable_ok
        if not matched:
            unexpected_losses += 1
        executed += 1
        changes[outcome["decision"]] = changes.get(outcome["decision"], 0) + 1
        results.append(
            {
                "id": vec["id"],
                "profile": vec["profile"],
                "expected": vec["expect"],
                "actual": outcome["decision"],
                "immutableInputs": immutable_ok,
                "ok": matched,
            }
        )

    # Negative test: shifted R must return 412 stale_remote
    neg_status, neg_code = commit_conditional(
        expected_remote_etag='"r12"',
        current_remote_etag='"r13"',
        has_write_access=True,
        mode_matches=True,
    )
    negative_ok = (neg_status == 412 and neg_code == "stale_remote")

    report = {
        "ok": unexpected_losses == 0 and negative_ok,
        "profile": args.profile,
        "allowlist_count": len(allowlist["profiles"]),
        "executed_vectors": executed,
        "unexpected_losses": unexpected_losses,
        "change_summary": changes,
        "negative_test_stale_remote": {
            "status": neg_status,
            "code": neg_code,
            "ok": negative_ok,
        },
        "evidence": "plan/office-next/evidence/MG10/report.md",
        "results": results,
    }
    print(json.dumps(report, indent=2, ensure_ascii=False))
    return 0 if report["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
