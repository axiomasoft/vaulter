#!/usr/bin/env python3
"""Independent oracle and integrity checker for tests/office-corpus."""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import sys
import tempfile
import xml.etree.ElementTree as ET
import zipfile
from pathlib import Path
from typing import Any, Callable, Dict, List, Tuple

SCRIPT_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(SCRIPT_DIR))

from generators.document import DOCUMENT_GENERATORS, build_deterministic_zip  # noqa: E402
from generators.workbook import WORKBOOK_GENERATORS  # noqa: E402

REQUIRED_FIELDS = (
    "fixtureId",
    "owner",
    "generator",
    "sourceRevision",
    "rights",
    "sha256",
    "feature",
    "oracle",
    "expected",
    "limits",
    "hosts",
)
ALLOWED_RIGHTS = {"local-generated", "customer-private", "third-party"}

NS_SSML = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
NS_WML = "http://schemas.openxmlformats.org/wordprocessingml/2006/main"
NS_REL = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
NS_PKG_REL = "http://schemas.openxmlformats.org/package/2006/relationships"
NS_CORPUS = "urn:vaulter:corpus"

ALL_GENERATORS: Dict[str, Callable[[], bytes]] = {}
ALL_GENERATORS.update(WORKBOOK_GENERATORS)
ALL_GENERATORS.update(DOCUMENT_GENERATORS)


def sha256_hex(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def load_index(index_path: Path) -> List[Dict[str, Any]]:
    records: List[Dict[str, Any]] = []
    for lineno, raw in enumerate(index_path.read_text(encoding="utf-8").splitlines(), start=1):
        line = raw.strip()
        if not line:
            continue
        try:
            obj = json.loads(line)
        except json.JSONDecodeError as exc:
            raise ValueError(f"{index_path}:{lineno}: invalid JSON: {exc}") from exc
        if not isinstance(obj, dict):
            raise ValueError(f"{index_path}:{lineno}: record must be a JSON object")
        records.append(obj)
    return records


def validate_record_schema(record: Dict[str, Any]) -> List[str]:
    errors: List[str] = []
    for field in REQUIRED_FIELDS:
        if field not in record or record[field] in (None, ""):
            errors.append(f"missing required field: {field}")
    rights = record.get("rights")
    if rights not in ALLOWED_RIGHTS:
        errors.append(f"invalid rights value: {rights!r} (allowed: {sorted(ALLOWED_RIGHTS)})")
    if rights in {"customer-private", "third-party"} and not record.get("redistributionConfirmed"):
        errors.append(
            f"rights={rights!r} lacks redistributionConfirmed=true; blocked from distribution"
        )
    return errors


def _read_zip_xml(zf: zipfile.ZipFile, part_name: str) -> ET.Element:
    return ET.fromstring(zf.read(part_name))


def oracle_xlsx_very_hidden(data: bytes, expected: Dict[str, Any]) -> Tuple[bool, str]:
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        wb = _read_zip_xml(zf, "xl/workbook.xml")
        sheets = wb.findall(f".//{{{NS_SSML}}}sheet")
        states = {s.attrib.get("name"): s.attrib.get("state", "visible") for s in sheets}
    exp_count = expected["sheetCount"]
    exp_target = expected["hiddenSheetName"]
    exp_state = expected["hiddenSheetState"]
    if len(sheets) != exp_count:
        return False, f"expected {exp_count} sheets, got {len(sheets)}"
    if states.get(exp_target) != exp_state:
        return False, f"sheet {exp_target!r} state={states.get(exp_target)!r}, expected {exp_state!r}"
    return True, "ok"


def oracle_xlsx_shared_column(data: bytes, expected: Dict[str, Any]) -> Tuple[bool, str]:
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        sheet = _read_zip_xml(zf, "xl/worksheets/sheet1.xml")
        master_ref = None
        master_text = None
        shared_cells: List[str] = []
        for c in sheet.findall(f".//{{{NS_SSML}}}c"):
            f_el = c.find(f"{{{NS_SSML}}}f")
            if f_el is not None and f_el.attrib.get("t") == "shared":
                if f_el.attrib.get("si") == expected["sharedIndex"]:
                    shared_cells.append(c.attrib.get("r", ""))
                    if f_el.attrib.get("ref"):
                        master_ref = f_el.attrib.get("ref")
                        master_text = f_el.text
    if master_ref != expected["ref"]:
        return False, f"shared ref={master_ref!r}, expected {expected['ref']!r}"
    if master_text != expected["masterFormula"]:
        return False, f"masterFormula={master_text!r}, expected {expected['masterFormula']!r}"
    if len(shared_cells) != expected["cellCount"]:
        return False, f"shared cellCount={len(shared_cells)}, expected {expected['cellCount']}"
    return True, "ok"


def oracle_docx_custom_xml(data: bytes, expected: Dict[str, Any]) -> Tuple[bool, str]:
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        if expected["partName"] not in zf.namelist():
            return False, f"missing part {expected['partName']!r}"
        rels = _read_zip_xml(zf, "word/_rels/document.xml.rels")
        targets = [r.attrib.get("Target") for r in rels.findall(f"{{{NS_PKG_REL}}}Relationship")]
        if expected["relTarget"] not in targets:
            return False, f"missing rel target {expected['relTarget']!r} in {targets}"
        item = _read_zip_xml(zf, expected["partName"])
        status_el = item.find(f"{{{NS_CORPUS}}}status")
        actual_status = status_el.text if status_el is not None else None
        if actual_status != expected["status"]:
            return False, f"status={actual_status!r}, expected {expected['status']!r}"
    return True, "ok"


def oracle_docx_alt_chunk(data: bytes, expected: Dict[str, Any]) -> Tuple[bool, str]:
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        if expected["partName"] not in zf.namelist():
            return False, f"missing part {expected['partName']!r}"
        doc = _read_zip_xml(zf, "word/document.xml")
        alt_chunks = doc.findall(f".//{{{NS_WML}}}altChunk")
        if len(alt_chunks) != expected["count"]:
            return False, f"altChunk count={len(alt_chunks)}, expected {expected['count']}"
        rid = alt_chunks[0].attrib.get(f"{{{NS_REL}}}id")
        if rid != expected["relId"]:
            return False, f"altChunk r:id={rid!r}, expected {expected['relId']!r}"
        rels = _read_zip_xml(zf, "word/_rels/document.xml.rels")
        rel_map = {
            r.attrib.get("Id"): r.attrib.get("Target")
            for r in rels.findall(f"{{{NS_PKG_REL}}}Relationship")
        }
        if rel_map.get(rid) != expected["relTarget"]:
            return False, f"rel target={rel_map.get(rid)!r}, expected {expected['relTarget']!r}"
    return True, "ok"


ORACLES: Dict[str, Callable[[bytes, Dict[str, Any]], Tuple[bool, str]]] = {
    "xlsx.veryHidden.1": oracle_xlsx_very_hidden,
    "xlsx.sharedColumn.1": oracle_xlsx_shared_column,
    "docx.customXml.1": oracle_docx_custom_xml,
    "docx.altChunk.1": oracle_docx_alt_chunk,
}


def mutate_zip_part(data: bytes, part_name: str, old: bytes, new: bytes) -> bytes:
    """Replace a byte sequence inside a single ZIP part while keeping determinism."""
    entries: List[Tuple[str, bytes]] = []
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        for name in zf.namelist():
            payload = zf.read(name)
            if name == part_name:
                assert old in payload, f"{old!r} not found in {part_name}"
                payload = payload.replace(old, new, 1)
            entries.append((name, payload))
    return build_deterministic_zip(entries)


def run_mutation_checks(artifacts: Dict[str, bytes], index_by_id: Dict[str, Dict[str, Any]]) -> None:
    cases = [
        (
            "xlsx.veryHidden.1",
            "xl/workbook.xml",
            b'state="veryHidden"',
            b'state="hidden"',
        ),
        (
            "xlsx.sharedColumn.1",
            "xl/worksheets/sheet1.xml",
            b'ref="C2:C4"',
            b'ref="C2:C3"',
        ),
        (
            "docx.customXml.1",
            "customXml/item1.xml",
            b"<status>approved</status>",
            b"<status>draft</status>",
        ),
        (
            "docx.altChunk.1",
            "word/document.xml",
            b'r:id="rIdAlt1"',
            b'r:id="rIdWrong"',
        ),
    ]
    for fid, part, old, new in cases:
        mutated = mutate_zip_part(artifacts[fid], part, old, new)
        ok, msg = ORACLES[fid](mutated, index_by_id[fid]["expected"])
        if ok:
            raise AssertionError(f"mutation check FAILED: {fid} still passed after mutating {part}")
        print(f"MUTATION_CAUGHT {fid}: {msg}")


def run_negative_rights_check() -> None:
    bad_record = {
        "fixtureId": "xlsx.unlicensed.neg",
        "owner": "unknown",
        "generator": "none",
        "sourceRevision": "unknown",
        "rights": "third-party",
        "sha256": "0" * 64,
        "feature": "negative-rights-test",
        "oracle": "none",
        "expected": {},
        "limits": "blocked",
        "hosts": [],
    }
    errors = validate_record_schema(bad_record)
    if not errors:
        raise AssertionError("negative rights check FAILED: unconfirmed third-party record was accepted")
    print(f"NEGATIVE_RIGHTS_BLOCKED {bad_record['fixtureId']}: {'; '.join(errors)}")


def main() -> int:
    parser = argparse.ArgumentParser(description="Office corpus generator & independent oracle")
    parser.add_argument("--index", type=Path, default=SCRIPT_DIR / "index.jsonl")
    parser.add_argument("--output-dir", type=Path, default=None)
    parser.add_argument("--regenerate", action="store_true")
    parser.add_argument("--verify", action="store_true")
    parser.add_argument("--print-hashes", action="store_true")
    args = parser.parse_args()

    if args.print_hashes:
        for fid, gen in sorted(ALL_GENERATORS.items()):
            data = gen()
            print(f"{fid} sha256={sha256_hex(data)} bytes={len(data)}")
        return 0

    records = load_index(args.index)
    if not records:
        print(f"ERROR: empty index {args.index}", file=sys.stderr)
        return 1

    index_by_id: Dict[str, Dict[str, Any]] = {}
    for rec in records:
        errors = validate_record_schema(rec)
        if errors:
            print(f"ERROR: {rec.get('fixtureId')}: {'; '.join(errors)}", file=sys.stderr)
            return 1
        fid = rec["fixtureId"]
        if fid in index_by_id:
            print(f"ERROR: duplicate fixtureId {fid}", file=sys.stderr)
            return 1
        index_by_id[fid] = rec

    out_dir_ctx = None
    out_dir = args.output_dir
    if out_dir is None:
        out_dir_ctx = tempfile.TemporaryDirectory(prefix="office-corpus-")
        out_dir = Path(out_dir_ctx.name)
    else:
        out_dir.mkdir(parents=True, exist_ok=True)

    try:
        artifacts: Dict[str, bytes] = {}
        if args.regenerate:
            for fid, rec in index_by_id.items():
                if rec["rights"] != "local-generated":
                    continue
                if fid not in ALL_GENERATORS:
                    print(f"ERROR: no generator registered for {fid}", file=sys.stderr)
                    return 1
                data = ALL_GENERATORS[fid]()
                ext = "xlsx" if fid.startswith("xlsx.") else "docx"
                target = out_dir / f"{fid}.{ext}"
                target.write_bytes(data)
                actual_sha = sha256_hex(data)
                if actual_sha != rec["sha256"]:
                    print(
                        f"ERROR: sha256 mismatch for {fid}: expected {rec['sha256']}, got {actual_sha}",
                        file=sys.stderr,
                    )
                    return 1
                artifacts[fid] = data
                print(f"REGENERATED {fid} bytes={len(data)} sha256={actual_sha}")

        if args.verify:
            for fid, rec in index_by_id.items():
                if fid not in artifacts:
                    if fid in ALL_GENERATORS:
                        artifacts[fid] = ALL_GENERATORS[fid]()
                    else:
                        print(f"ERROR: missing artifact for {fid}", file=sys.stderr)
                        return 1
                ok, msg = ORACLES[fid](artifacts[fid], rec["expected"])
                if not ok:
                    print(f"ERROR: oracle failed for {fid}: {msg}", file=sys.stderr)
                    return 1
                print(f"VERIFIED {fid}: {msg}")

            run_mutation_checks(artifacts, index_by_id)
            run_negative_rights_check()
    finally:
        if out_dir_ctx is not None:
            out_dir_ctx.cleanup()

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
