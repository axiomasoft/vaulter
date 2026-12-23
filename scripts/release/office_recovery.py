#!/usr/bin/env python3
"""Capture a quiescent Office laboratory and rehearse a restore into a new local database."""

import argparse
import getpass
import hashlib
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from pathlib import Path

from office_artifacts import digest, read

SOURCE = "office_drill_source"
REQUIRED = {
    "v_documents", "v_document_revisions", "v_document_payloads", "v_document_revision_payloads",
    "v_document_sync_states", "v_document_revision_sync_states", "v_nodes", "v_node_grants",
    "v_collaboration_heads", "v_collaboration_receipts", "v_collaboration_updates", "v_collaboration_commands",
    "v_collaboration_permission_versions", "v_collaboration_client_ids", "v_outbox_consumers", "office_report_requests",
    "v_sheets_commands", "v_idempotency_keys", "v_document_releases", "v_document_release_sources",
    "v_document_revision_approvals", "v_document_revision_approval_sources", "v_outbox",
    "v_outbox_deliveries", "office_assignments", "office_notices", "office_receipts", "office_tasks",
}
STABLE = REQUIRED - {"v_outbox_consumers", "v_outbox", "v_outbox_deliveries", "office_notices", "office_receipts", "office_tasks"}


def save(path, data):
    with path.open("x") as output:
        json.dump(data, output, indent=2, sort_keys=True)
        output.write("\n")


def media_tree(path):
    files = {}
    for item in path.rglob("*"):
        if item.is_symlink() or not (item.is_file() or item.is_dir()):
            raise ValueError("the Media volume must contain only directories and regular files")
        if item.is_file():
            files[item.relative_to(path).as_posix()] = digest(item)
    if not files:
        raise ValueError("empty Media volume")
    return files


class Lab:
    def __init__(self, socket, port):
        self.socket = socket.resolve(strict=True)
        if not self.socket.is_dir() or self.socket.stat().st_uid != os.getuid() or self.socket.stat().st_mode & 0o077:
            raise ValueError("use a dedicated private PostgreSQL socket directory owned by the operator")
        self.env = dict(PATH=os.environ["PATH"], PGHOST=str(self.socket), PGPORT=str(port),
                        PGUSER=getpass.getuser(), PGOPTIONS="-c timezone=UTC -c datestyle=ISO,MDY",
                        PGTZ="UTC", PGCLIENTENCODING="UTF8")

    def require_source(self):
        marker = self.sql(SOURCE, "SELECT shobj_description(oid, 'pg_database') FROM pg_database "
                                  "WHERE datname = current_database()")
        if marker != "vaulter:isolated-office-drill":
            raise ValueError("missing laboratory database marker")

    def sql(self, db, query):
        return subprocess.check_output(["psql", "-XAtw", "-v", "ON_ERROR_STOP=1", "-d", db, "-c", query],
                                       text=True, env=self.env).strip()

    def inventory(self, db):
        tables = self.sql(db, "SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY 1").splitlines()
        if REQUIRED - set(tables):
            raise ValueError(f"incomplete pilot schema: {sorted(REQUIRED - set(tables))}")
        inventory = {}
        for table in tables:
            if not re.fullmatch(r"[a-z_][a-z0-9_]*", table):
                raise ValueError("unexpected lab table name")
            # Sort row fingerprints, retaining duplicates. Avoid logging row contents or payloads.
            query = f"""SELECT encode(sha256(convert_to(to_jsonb(t)::text, 'UTF8')), 'hex')
                        FROM public."{table}" t ORDER BY 1"""
            command = ["psql", "-XAtw", "-v", "ON_ERROR_STOP=1", "-d", db, "-c", query]
            checksum, count = hashlib.sha256(), 0
            with subprocess.Popen(command, env=self.env, stdout=subprocess.PIPE) as process:
                for line in process.stdout:
                    checksum.update(line)
                    count += 1
                if process.wait():
                    raise RuntimeError(f"unable to inventory {table}")
            inventory[table] = {"rows": count, "sha256": checksum.hexdigest()}
        sequences = self.sql(db, "SELECT json_build_array(sequencename, last_value) FROM pg_sequences "
                             "WHERE schemaname='public' ORDER BY sequencename")
        inventory["sequences"] = hashlib.sha256(sequences.encode()).hexdigest()
        return inventory

    def boundary(self, db):
        values = self.sql(db, """
            SELECT json_build_object(
                'outbox', (SELECT coalesce(max(outbox_seq), 0) FROM v_outbox),
                'rooms', (SELECT coalesce(json_agg(json_build_array(document_id::text, generation,
                    checkpoint_seq, head_seq, checkpoint_version) ORDER BY document_id, generation), '[]')
                    FROM v_collaboration_heads WHERE retired_at IS NULL),
                'receipts', (SELECT coalesce(json_agg(json_build_array(document_id::text,
                    generation, seq, update_id, sha256) ORDER BY document_id, generation, seq, update_id), '[]')
                    FROM v_collaboration_receipts),
                'sheets', (SELECT coalesce(json_agg(json_build_array(document_id::text, generation,
                    committed_position, receipt_id, fingerprint) ORDER BY document_id, generation, committed_position, receipt_id), '[]')
                    FROM v_sheets_commands WHERE state = 'committed'),
                'commands', (SELECT coalesce(json_agg(json_build_array(document_id::text, generation,
                    from_seq, to_seq, receipt_id) ORDER BY document_id, generation, to_seq, receipt_id), '[]')
                    FROM v_collaboration_commands WHERE state = 'committed'),
                'effects', (SELECT coalesce(json_agg(json_build_array(scope_digest, request_hash)
                    ORDER BY scope_digest), '[]') FROM v_idempotency_keys WHERE completed_at IS NOT NULL),
                'pending', (SELECT count(*) FROM v_outbox_deliveries
                    WHERE consumer_id='office.reviews' AND state='pending')
            )""")
        boundary = json.loads(values)
        boundary["agent"] = []
        if self.sql(db, "SELECT to_regclass('public.v_ai_owner_routes') IS NOT NULL") == "t":
            # Keep source, subject and project identifiers out of reconciliation reports.
            agent = self.sql(db, """
                SELECT coalesce(json_agg(json_build_array(proof) ORDER BY proof), '[]') FROM (
                    SELECT encode(sha256(convert_to(json_build_array(tenant_id, project_scope,
                        effective_subject, resource_id, command_id, proposal_id, owner_key, receipt_id,
                        encode(request_fingerprint, 'hex'))::text, 'UTF8')), 'hex') AS proof
                    FROM v_ai_owner_routes WHERE receipt_id IS NOT NULL
                ) routes""")
            boundary["agent"] = json.loads(agent)
        return boundary

    def capture(self, work, media, case, installation):
        self.require_source()
        if work.is_relative_to(media):
            raise ValueError("store the rehearsal outside Media")
        report = read(installation)
        if report.get("ok") is not True or report["profile"] not in ("regulated-review-office", "full-ai-office"):
            raise ValueError("provide a successful installation report for the pilot profile")
        point = self.boundary(SOURCE)
        if point["pending"] < 2 or not point["receipts"] or not point["sheets"]:
            raise ValueError("stage a confirmed edit, a Sheets change and two pending office.reviews deliveries")
        before = self.inventory(SOURCE)
        assisted = report["profile"] == "full-ai-office"
        evidence = read(case).get("agent")
        if assisted:
            if not isinstance(evidence, dict) or not point["agent"] or not before.get("v_ai_run_steps", {}).get("rows"):
                raise ValueError("a full AI drill requires a recorded run and the approved comment receipt")
            for field in ("proposal", "command", "receipt", "comment", "anchor_sha256", "value_sha256",
                          "run_id", "step_receipt", "step_resource"):
                if not isinstance(evidence.get(field), str) or not evidence[field]:
                    raise ValueError(f"missing agent evidence: {field}")
            if type(evidence.get("step_id")) is not int or evidence["step_id"] < 1:
                raise ValueError("specify the confirmed run step")
            if evidence.get("current") not in ("passed", "failed"):
                raise ValueError("record the current verification before capture")
        elif evidence is not None:
            raise ValueError("use the full AI profile for assisted verification")
        objects = media_tree(media)
        subprocess.run(["pg_dump", "-w", "-Fc", "--no-owner", "--no-acl", "-f", work / "db.dump", SOURCE],
                       env=self.env, check=True)
        shutil.copytree(media, work / "media", symlinks=True)
        if (self.inventory(SOURCE) != before or self.boundary(SOURCE) != point
                or media_tree(media) != objects or media_tree(work / "media") != objects):
            raise RuntimeError("writers changed the recovery point, quiesce the whole stack and start again")
        shutil.copyfile(case, work / "case.json")
        shutil.copyfile(installation, work / "installation.json")
        save(work / "point.json", dict(captured=datetime.now(timezone.utc).isoformat(), boundary=point,
                                       inventory=before, objects=objects, files={
                                           name: digest(work / name) for name in ("db.dump", "case.json", "installation.json")
                                       }))

    def restore(self, point_dir, expected, work, host, offline, invalidated_generation=None):
        start = time.monotonic()
        if digest(point_dir / "point.json") != expected:
            raise ValueError("recovery manifest differs from the independently recorded digest")
        point = read(point_dir / "point.json")
        for name in ("db.dump", "case.json", "installation.json"):
            if digest(point_dir / name) != point["files"][name]:
                raise ValueError(f"damaged {name}")
        if media_tree(point_dir / "media") != point["objects"]:
            raise ValueError("damaged Media snapshot")
        install = read(point_dir / "installation.json")
        if any(digest(host / name) != install["locks"][name] for name in ("composer.lock", "package-lock.json")):
            raise ValueError("restore with the matching release first")
        if any(p.name != ".env.example" for p in host.glob(".env*")):
            raise ValueError("supply a clean drill application with no environment files")
        if (host / "bootstrap/cache/config.php").exists():
            raise ValueError("cached host configuration is not supported")
        db = "office_restored_" + secrets.token_hex(8)
        print(f"isolated target {db}", file=sys.stderr)
        subprocess.run(["createdb", "-w", "--template=template0", db], env=self.env, check=True)
        subprocess.run(["pg_restore", "-w", "--single-transaction", "--no-owner", "--no-acl",
                        "-d", db, point_dir / "db.dump"], env=self.env, check=True)
        shutil.copytree(point_dir / "media", work / "media", symlinks=True)
        restored = self.inventory(db)
        if restored != point["inventory"] or self.boundary(db) != point["boundary"]:
            raise RuntimeError("database, journal or sequence mismatch before replay")
        if media_tree(work / "media") != point["objects"]:
            raise RuntimeError("Media mismatch before replay")
        restored_at = time.monotonic()
        env = dict(PATH=str(host / "node_modules/.bin") + os.pathsep + os.environ["PATH"],
                   APP_ENV="testing", APP_KEY=os.environ["OFFICE_DRILL_APP_KEY"],
                   DB_CONNECTION="pgsql", DB_HOST=str(self.socket), DB_PORT=self.env["PGPORT"],
                   DB_DATABASE=db, DB_USERNAME=self.env["PGUSER"], QUEUE_CONNECTION="sync",
                   SESSION_DRIVER="array", CACHE_STORE="array", MAIL_MAILER="array",
                   VAULTER_DISK="local", VAULTER_SCHEDULE_ENABLED="false", LOG_CHANNEL="stderr")
        code = Path(__file__).with_name("office_replay.php").resolve()
        subprocess.run(["php", code, point_dir / "case.json", work], cwd=host, env=env, check=True)
        replay = read(work / "replay.json")
        after = self.inventory(db)
        stable = STABLE | {name for name in restored if name.startswith("v_ai_")}
        changed = sorted(name for name in stable if restored[name] != after[name])
        if changed or self.boundary(db)["pending"] or not replay.get("ok"):
            raise RuntimeError(f"replay incomplete or owner data changed: {changed}")
        if not offline:
            self.require_source()
        current = None if offline else self.boundary(SOURCE)
        counts, later, missing = {}, {}, {}
        for category in ("receipts", "sheets", "commands", "effects", "agent"):
            known = {tuple(row) for row in point["boundary"][category]}
            counts[category] = len(known)
            if current is None:
                continue
            live = {tuple(row) for row in current[category]}
            later[category] = sorted(live - known, key=json.dumps)
            missing[category] = sorted(known - live, key=json.dumps)
        total_seconds = round(time.monotonic() - start, 3)
        captured_dt = datetime.fromisoformat(point["captured"])
        rpo_seconds = round(max(0.0, (datetime.now(timezone.utc) - captured_dt).total_seconds()), 3)
        save(work / "recovery.json", dict(database=db, snapshot=expected, captured=point["captured"],
                                         outbox_through=point["boundary"]["outbox"], rooms=point["boundary"]["rooms"],
                                         confirmed=counts, after_point=None if offline else later,
                                         absent_on_source=None if offline else missing,
                                         source_outbox_now=None if offline else current["outbox"],
                                         objects=len(point["objects"]), replay=replay,
                                         invalidated_device_generation=invalidated_generation,
                                         rpo_seconds=rpo_seconds,
                                         rto_seconds=total_seconds,
                                         restore_seconds=round(restored_at - start, 3),
                                         total_seconds=total_seconds))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--socket", type=Path, required=True)
    parser.add_argument("--port", type=int, default=5432)
    commands = parser.add_subparsers(dest="action", required=True)
    capture = commands.add_parser("capture")
    for option in ("media", "case", "installation"):
        capture.add_argument("--" + option, type=Path, required=True)
    restore = commands.add_parser("restore")
    restore.add_argument("--offline", action="store_true", help="source lost, later operations unknown")
    restore.add_argument("--invalidated-generation", type=int, default=None,
                         help="previous device generation invalidated during recovery")
    restore.add_argument("--point", type=Path, required=True)
    restore.add_argument("--sha256", required=True)
    restore.add_argument("--host", type=Path, required=True)
    args = parser.parse_args()
    lab = Lab(args.socket, args.port)
    work = Path(tempfile.mkdtemp(prefix="office-recovery-")).resolve()
    print(work, flush=True)
    if args.action == "capture":
        lab.capture(work, args.media.resolve(strict=True), args.case, args.installation)
        print(digest(work / "point.json"))
    else:
        lab.restore(args.point.resolve(strict=True), args.sha256, work, args.host.resolve(strict=True), args.offline,
                    args.invalidated_generation)


if __name__ == "__main__":
    main()
