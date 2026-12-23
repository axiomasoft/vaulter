#!/usr/bin/env python3
"""Install one Office profile in a new Laravel application and retain independent evidence."""

import argparse
import base64
import json
import os
import re
import secrets
import subprocess
import sys
import tarfile
import tempfile
import zipfile
from pathlib import Path
from urllib.parse import unquote, urlsplit

from office_artifacts import compare, composer_packages, digest, distribution, read, verify_archive_hashes


def write(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n")


def registry(url):
    endpoint = urlsplit(url)
    if endpoint.scheme != "https" or not endpoint.hostname or endpoint.username or endpoint.query or endpoint.fragment:
        raise ValueError("expected an HTTPS registry without credentials or URL parameters")
    return url


def candidate_set(archives, plan, profile, executor):
    required = set(profile["required"]) | {"axiomasoft/vaulter"}
    if profile["alternatives"]:
        if executor not in profile["alternatives"]:
            raise ValueError("choose a single supported executor for the AI profile")
        required.add(executor)
    elif executor:
        raise ValueError("the selected profile has no executor")
    names = {name for name in required if plan["catalog"][name]["kind"] != "images"}
    result = {}
    for path in archives.iterdir():
        if path.suffix not in {".zip", ".whl", ".tgz"}:
            continue
        kind, meta, _ = distribution(path)
        name = meta["name"]
        if name not in names:
            continue
        if name in result or kind != plan["catalog"][name]["kind"]:
            raise ValueError(f"{name}: ambiguous distribution")
        if not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+", meta["version"]):
            raise ValueError(f"{name}: an exact release version is required")
        result[name] = (kind, meta["version"], path)
    if names - result.keys():
        raise ValueError(f"missing release distributions: {sorted(names - result.keys())}")
    return result, sorted(required - names)


def from_archive(app, url, candidate):
    parsed = urlsplit(url)
    if parsed.scheme not in ("file", "") or parsed.netloc:
        return False
    return (app / unquote(parsed.path)).resolve() == candidate.resolve()


def check_channel(app, candidates, local):
    composer = composer_packages(app / "composer.lock")
    npm = read(app / "package-lock.json")["packages"]
    for name, (kind, version, path) in candidates.items():
        if kind == "php":
            url = composer[name].get("dist", {}).get("url", "")
            if local and not from_archive(app, url, path):
                raise ValueError(f"{name}: Composer did not select the supplied ZIP")
        if kind == "npm":
            url = npm["node_modules/" + name].get("resolved", "")
            if local and not from_archive(app, url, path):
                raise ValueError(f"{name}: npm did not select the supplied tarball")
        if kind == "python":
            (installed,) = read(app / "wheel-report.json")["install"]
            info = installed["download_info"]
            url = info["url"]
            if installed["metadata"]["version"] != version or info["archive_info"]["hashes"]["sha256"] != digest(path):
                raise ValueError(f"{name}: unexpected wheel version or SHA-256")
            if local and not from_archive(app, url, path):
                raise ValueError(f"{name}: pip did not select the supplied wheel")
            if not local and (urlsplit(url).scheme != "https" or not urlsplit(url).hostname):
                raise ValueError(f"{name}: expected an HTTPS wheel download")
    if local:
        return
    for name, entry in composer_packages(app / "composer.lock").items():
        if entry.get("type") == "metapackage":
            continue
        dist = entry.get("dist", {})
        if dist.get("type") != "zip" or not dist.get("url", "").startswith("https://"):
            raise ValueError(f"{name}: expected a remote Composer ZIP")
    for path, entry in read(app / "package-lock.json")["packages"].items():
        if path and (entry.get("link") or not entry.get("resolved", "").startswith("https://")):
            raise ValueError(f"{path}: expected a remote npm distribution")


def qualify(args, work, report):
    app = work / "host"
    env = {key: os.environ[key] for key in ("PATH", "HOME", "LANG", "COMPOSER_AUTH", "NPM_CONFIG_USERCONFIG",
                                            "PIP_CONFIG_FILE", "SSL_CERT_FILE") if key in os.environ}
    env.update(APP_ENV="testing", APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
               COMPOSER_HOME=str(work / "composer"), COMPOSER_CACHE_DIR=str(work / "cache"),
               NPM_CONFIG_CACHE=str(work / "npm-cache"), DB_CONNECTION="sqlite",
               DB_DATABASE=str(app / "database/database.sqlite"), CACHE_STORE="array",
               SESSION_DRIVER="array", QUEUE_CONNECTION="sync", MAIL_MAILER="array",
               VAULTER_SCHEDULE_ENABLED="false", LOG_CHANNEL="stderr")

    def run(stage, command, cwd=app):
        report["stage"] = stage
        result = subprocess.run(command, cwd=cwd, env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE)
        if stage == "doctor":
            (work / "doctor.json").write_bytes(result.stdout)
        if result.returncode:
            raise RuntimeError(f"{stage} failed (exit {result.returncode})")
        return result.stdout

    checker = Path(__file__).with_name("check-ecosystem-manifests.php").resolve()
    plan = json.loads(run("catalog", ["php", checker, "--json", "--office", f"--root={args.root}"], work))
    profile = plan["profiles"][args.profile]
    report["revisions"] = {}
    for repo in plan["repos"]:
        git = ["git", "-C", args.root / repo]
        if run("clean sources", git + ["status", "--porcelain"], work):
            raise ValueError(f"dirty checkout: {repo}")
        report["revisions"][repo] = run("revision", git + ["rev-parse", "HEAD"], work).decode().strip()

    report["stage"] = "release inventory"
    candidates, images = candidate_set(args.archives, plan, profile, args.executor)
    report["stage"] = "archive integrity"
    expected_hashes = read(args.checksums) if getattr(args, "checksums", None) else None
    verify_archive_hashes(args.archives, expected_hashes)
    local = args.channel == "source-consumer"
    run("laravel", ["composer", "create-project", "--no-install", "--no-scripts", "--no-interaction",
                    "laravel/laravel", app, "v13.11.0"], work)
    manifest = read(app / "composer.json")
    manifest["require"] = {"php": "^8.4", "laravel/framework": "^13.0"}
    manifest["require-dev"] = {}
    manifest["repositories"] = []
    if local:
        manifest["repositories"].append({"type": "artifact", "url": str(args.archives)})
    if args.composer_registry:
        manifest["repositories"].append({"type": "composer", "url": registry(args.composer_registry)})
    npm = {}
    for name, (kind, version, path) in candidates.items():
        if kind == "php":
            manifest["require"][name] = version
        elif kind == "npm":
            npm[name] = path.as_uri() if local else version
        elif kind == "python":
            wheel = path if local else name + "==" + version
            run("wheel", [sys.executable, "-m", "pip", "install", "--no-input", "--no-cache-dir",
                          "--only-binary=:all:", "--no-deps", "--report", "wheel-report.json", "--target", "site-packages", wheel])
    write(app / "composer.json", manifest)
    write(app / "package.json", {"private": True, "dependencies": npm})
    run("composer", ["composer", "update", "--prefer-dist", "--no-dev", "--no-interaction", "--no-scripts"])
    run("npm", ["npm", "install", "--ignore-scripts", "--no-audit", "--no-fund"])
    report["stage"] = "installation channel"
    check_channel(app, candidates, local)
    deployed = {}
    for name in images:
        pinned = read(args.archives / "images.json")[name]
        if not re.fullmatch(r"sha256:[0-9a-f]{64}", pinned):
            raise ValueError(f"{name}: missing immutable image digest")
        reference = f"{name}@{pinned}"
        if not local:
            run("image pull", ["docker", "pull", reference])
        observed = json.loads(run("image inspect", ["docker", "image", "inspect", reference]))
        if reference not in observed[0]["RepoDigests"]:
            raise ValueError(f"{name}: image identity mismatch")
        deployed[name] = pinned
    write(app / "images.json", deployed)
    report["locks"] = {name: digest(app / name) for name in ("composer.lock", "package-lock.json")}
    report["stage"] = "installed files"
    comparison = compare(args.root, plan["catalog"], profile, args.archives, app)
    report["packages"] = comparison["packages"]
    if comparison["errors"]:
        report["differences"] = comparison["errors"]
        raise ValueError("consumer differs from the release inventory")
    Path(env["DB_DATABASE"]).touch()
    env["PATH"] = str(app / "node_modules/.bin") + os.pathsep + env["PATH"]
    php = ["php", "artisan", "--no-interaction"]
    run("discovery", php + ["package:discover"])
    run("migration", php + ["migrate", "--force"])
    run("install", php + ["vaulter:install", "--migrate"])
    # The fresh skeleton provides web authentication and has no Sanctum dependency.
    config = app / "config/vaulter.php"
    config.write_text(config.read_text().replace("'auth:sanctum'", "'auth:web'"))
    doctor = json.loads(run("doctor", php + ["vaulter:doctor", "--json"]))
    if doctor.get("schema") != "vaulter.doctor/v1" or doctor["summary"]["error"]:
        raise ValueError("doctor reported an invalid host")
    report.update(doctor=doctor["summary"], doctor_sha256=digest(work / "doctor.json"), stage="installed", ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[3])
    parser.add_argument("--archives", type=Path)
    parser.add_argument("--profile", required=True)
    parser.add_argument("--channel", choices=("source-consumer", "customer-dist"))
    parser.add_argument("--executor")
    parser.add_argument("--composer-registry")
    args = parser.parse_args()
    if args.archives is None or args.channel is None:
        parser.error("--archives and --channel are required to perform a real installation (profile=" + args.profile + ")")
    args.archives, args.root = args.archives.resolve(strict=True), args.root.resolve(strict=True)
    work = Path(tempfile.mkdtemp(prefix="office-install-")).resolve()
    report = {"profile": args.profile, "channel": args.channel, "ok": False}
    try:
        qualify(args, work, report)
    except (OSError, EOFError, RuntimeError, KeyError, TypeError, ValueError, tarfile.TarError, zipfile.BadZipFile) as error:
        report["error"] = str(error)
    finally:
        write(work / "installation.json", report)
        print(work / "installation.json")
    return 0 if report["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
