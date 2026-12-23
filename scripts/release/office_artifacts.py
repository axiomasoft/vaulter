#!/usr/bin/env python3
"""Compare a release profile with locally built distributions and a clean consumer."""

import argparse
import base64
import hashlib
import json
import re
import subprocess
import sys
import tarfile
import tomllib
import zipfile
from email.parser import BytesParser
from pathlib import Path


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def verify_archive_hashes(archives, expected_hashes=None):
    """Verify archive SHA-256 digests against a checksums.json manifest before launching a consumer."""
    if expected_hashes is None:
        checksums_path = Path(archives) / "checksums.json"
        if not checksums_path.is_file():
            return
        expected_hashes = read(checksums_path)
    if not isinstance(expected_hashes, dict):
        raise TypeError("expected_hashes must be a mapping of archive filename to sha256 digest")
    for filename, expected in sorted(expected_hashes.items()):
        if not isinstance(filename, str) or Path(filename).is_absolute() or ".." in Path(filename).parts:
            raise ValueError(f"invalid archive filename in checksums: {filename}")
        archive_path = Path(archives) / filename
        if not archive_path.is_file():
            raise ValueError(f"missing archive for checksum verification: {filename}")
        actual = digest(archive_path)
        if actual != expected:
            raise ValueError(f"archive hash mismatch for {filename}: expected {expected}, got {actual}")


def read(path, default=None):
    if default is not None and not path.exists():
        return default
    data = json.loads(path.read_bytes())
    if not isinstance(data, dict):
        raise TypeError(f"{path}: expected a JSON object")
    return data


def distribution(path):
    """Read metadata and fingerprint files without extracting or importing candidate code."""
    files = {}

    def record(name, stream):
        if not name or Path(name).is_absolute() or ".." in Path(name).parts or name in files:
            raise ValueError(f"invalid or duplicate member {name}")
        files[name] = hashlib.file_digest(stream, "sha256").hexdigest()

    if path.suffix == ".tgz":
        with tarfile.open(path, "r:gz") as archive:
            for item in archive:
                if item.isdir():
                    continue
                if not item.isfile() or not item.name.startswith("package/"):
                    raise ValueError(f"unexpected member {item.name}")
                record(item.name[8:], archive.extractfile(item))
            return "npm", json.load(archive.extractfile("package/package.json")), files

    with zipfile.ZipFile(path) as archive:
        for item in archive.infolist():
            if not item.is_dir():
                with archive.open(item) as stream:
                    record(item.filename, stream)
        if path.suffix == ".whl":
            (metadata,) = [name for name in files if name.endswith(".dist-info/METADATA")]
            message = BytesParser().parsebytes(archive.read(metadata))
            return "python", {"name": message["Name"], "version": message["Version"]}, files
        return "php", json.loads(archive.read("composer.json")), files


def check_manifest(kind, source, bundled, version):
    if kind == "python":
        project = tomllib.loads((source / "pyproject.toml").read_text())["project"]
        if project["name"] != bundled["name"] or project["version"] != version:
            raise ValueError(f"{source}/pyproject.toml differs from wheel metadata")
        return
    path = source / ("composer.json" if kind == "php" else "package.json")
    original = read(path)
    if kind == "php":
        original["version"] = version
        original.pop("repositories", None)
        for section in ("require", "require-dev"):
            for name, constraint in original.get(section, {}).items():
                if constraint == "self.version":
                    original[section][name] = version
    for field in sorted(original.keys() | bundled.keys()):
        if field not in original or field not in bundled or original[field] != bundled[field]:
            expected, actual = original.get(field), bundled.get(field)
            if isinstance(expected, dict) and isinstance(actual, dict):
                field += "." + next(
                    key
                    for key in sorted(expected.keys() | actual.keys())
                    if key not in actual or key not in expected or expected[key] != actual[key]
                )
            raise ValueError(f"{path} differs from archive in {field}")


def check_files(source, dest, files, kind):
    for name, fingerprint in files.items():
        path = dest / name
        if kind == "python" and name.endswith(".dist-info/RECORD"):
            continue  # pip appends generated files to this index.
        if not path.resolve().is_relative_to(dest.resolve()) or path.is_symlink() or digest(path) != fingerprint:
            raise ValueError(f"{path} differs from archive")
    runtime = {
        "php": ("src", "config", "database", "resources", "routes"),
        "npm": ("dist", "contracts"),
        "python": ("vaulter_office",),
    }
    for folder in runtime[kind]:
        for base in (source, dest):
            for path in (base / folder).rglob("*"):
                if not path.is_file() or "__pycache__" in path.parts:
                    continue
                if files.get(path.relative_to(base).as_posix()) != digest(path):
                    raise ValueError(f"{path} differs from archive")
        for member in files:
            if member.startswith(folder + "/") and not (source / member).is_file():
                raise ValueError(f"{source / member} missing from source")


def check_ranges(results, catalog, app):
    # office-profiles.php admits only these v1 constraints. Reject new forms until qualified.
    for name, result in results.items():
        spec = catalog[name]
        for field in ("source_ranges", "tested_ranges"):
            for peer, constraint in spec.get(field, {}).items():
                version = results.get(peer, {}).get("version", "")
                if constraint == "self.version":
                    constraint = result["version"]
                if constraint in {"^1.0", "^1.0.0"}:
                    matches = re.fullmatch(r"1\.\d+\.\d+", version)
                else:
                    matches = version == constraint
                if not matches:
                    yield f"{name}: {peer} {version or 'absent'} outside {constraint} in {app}"


def composer_packages(path):
    result = {}
    packages = read(path).get("packages")
    if not isinstance(packages, list):
        raise TypeError(f"{path}: invalid packages")
    for package in packages:
        if not isinstance(package, dict) or not isinstance(package.get("name"), str) or package["name"] in result:
            raise ValueError(f"{path}: invalid or duplicate package")
        result[package["name"]] = package
    return result


def check_composer(app, path, metadata, package, locked):
    index = app / "vendor/composer/installed.json"
    dist = package.get("dist")
    meta = metadata.get("type") == "metapackage"
    if package.get("version") != metadata["version"] or package.get("type", "library") != metadata.get("type", "library"):
        raise ValueError(f"{index} has a different package type or version for {metadata['name']}")
    if not (meta and dist is None) and (not isinstance(dist, dict) or dist.get("type") != "zip"):
        raise ValueError(f"{index} requires ZIP version {metadata['version']}")
    if package.get("require", {}) != metadata.get("require", {}):
        raise ValueError(f"dependency drift in {index}")
    expected_path = None if metadata.get("type") == "metapackage" else "../" + metadata["name"]
    if package.get("install-path") != expected_path:
        raise ValueError(f"unexpected install-path in {index}")
    if dist and dist.get("shasum"):
        # Composer artifact repositories record a SHA-1 checksum in addition to our SHA-256.
        with path.open("rb") as stream:
            checksum = hashlib.file_digest(stream, "sha1").hexdigest()
        if dist["shasum"] != checksum:
            raise ValueError(f"{path} differs from shasum in {index}")
    for key in ("version", "type", "dist", "require", "autoload"):
        if package.get(key) != locked.get(key):
            raise ValueError(f"{key} differs between {index} and {app}/composer.lock")


def compare(root, catalog, profile, archives, app):
    results, errors, builds = {}, [], {}
    for path in sorted(archives.iterdir()):
        if path.suffix not in {".tgz", ".whl", ".zip"}:
            continue
        try:
            kind, metadata, files = distribution(path)
            name = metadata["name"]
            if not isinstance(name, str) or not name:
                raise ValueError("missing package name")
            if name in builds:
                raise ValueError(f"duplicate archive for {name}")
            builds[name] = path, kind, metadata, files
        except (
            ValueError,
            TypeError,
            KeyError,
            OSError,
            EOFError,
            RuntimeError,
            tarfile.TarError,
            zipfile.BadZipFile,
        ) as exc:
            errors.append(f"{path}: {exc}")

    vendor = app / "vendor"
    installed = composer_packages(vendor / "composer/installed.json")
    locked = composer_packages(app / "composer.lock")
    present = set(installed) | set(locked)
    npm = read(app / "package-lock.json").get("packages")
    if not isinstance(npm, dict):
        raise TypeError(f"{app}/package-lock.json: invalid packages")
    for key in npm:
        name = key.rsplit("node_modules/", 1)[-1]
        if name.startswith("@vaulter/"):
            present.add(name)
            if key != "node_modules/" + name:
                errors.append(f"{name}: nested package at {app / key}")
    for folder in [vendor / "axiomasoft", app / "node_modules/@vaulter"]:
        if folder.exists():
            present.update(folder.name + "/" + p.name for p in folder.iterdir() if p.is_dir())
    images = read(app / "images.json", {})
    present.update(images)
    site = app / "site-packages"
    for path in site.glob("*.dist-info/METADATA"):
        name = BytesParser().parsebytes(path.read_bytes())["Name"]
        if not name:
            raise ValueError(f"{path}: missing package name")
        present.add(name)
    for name in sorted(present):
        if name in profile["forbidden"] or (
            name.startswith(("axiomasoft/vaulter", "@vaulter/")) and name not in catalog
        ):
            errors.append(f"{name}: forbidden in {app}")

    required = set(profile["required"]) | (set(profile["optional"]) & present)
    if profile["alternatives"]:
        selected = present.intersection(profile["alternatives"])
        if len(selected) != 1:
            errors.append(f"{app}: expected one executor from {profile['alternatives']}, found {sorted(selected)}")
        required.update(selected)

    for name in sorted(required):
        spec = catalog[name]
        source = root / spec["repo"] / spec["path"]
        try:
            if spec["kind"] == "images":
                pinned = read(archives / "images.json", {}).get(name, "")
                if (
                    not source.is_dir()
                    or not isinstance(pinned, str)
                    or not re.fullmatch("sha256:[a-f0-9]{64}", pinned)
                    or images.get(name) != pinned
                ):
                    raise ValueError(f"missing or different image in {archives}/images.json and {app}/images.json")
                results[name] = {"digest": pinned}
                continue
            if name not in builds:
                raise ValueError(f"missing archive in {archives}")
            path, kind, metadata, files = builds[name]
            version = metadata["version"]
            if spec["kind"] != kind or not isinstance(version, str) or not version:
                raise ValueError(f"wrong kind or missing version in {path}")
            check_manifest(kind, source, metadata, version)
            if kind == "php":
                check_composer(app, path, metadata, installed.get(name, {}), locked.get(name, {}))
                dest = vendor / name
            elif kind == "npm":
                dest = app / "node_modules" / name
                lock = npm.get("node_modules/" + name, {})
                with path.open("rb") as stream:
                    checksum = hashlib.file_digest(stream, "sha512").digest()
                integrity = "sha512-" + base64.b64encode(checksum).decode()
                if not isinstance(lock, dict) or lock.get("version") != version or lock.get("integrity") != integrity:
                    raise ValueError(f"version or integrity mismatch in {app}/package-lock.json")
            else:
                dest = site
            if spec.get("role") != "metapackage":
                if not dest.resolve().is_relative_to(app.resolve()) or dest.is_symlink():
                    raise ValueError(f"expected a clean install in {dest}")
                check_files(source, dest, files, kind)
            results[name] = {"version": version, "archive": path.name, "sha256": digest(path)}
        except (KeyError, OSError, TypeError, ValueError) as exc:
            errors.append(f"{name} ({source}): {exc}")
    errors.extend(check_ranges(results, catalog, app))
    return {"packages": results, "errors": errors}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[3])
    parser.add_argument("--profile", required=True)
    parser.add_argument("--archives", type=Path, required=True)
    parser.add_argument("--consumer", type=Path, required=True)
    args = parser.parse_args()
    checker = Path(__file__).with_name("check-ecosystem-manifests.php")
    command = ["php", str(checker), "--json", "--office", f"--root={args.root}"]
    report = {"profile": args.profile, "errors": []}
    try:
        process = subprocess.run(command, capture_output=True, check=False)
        plan = json.loads(process.stdout)
        if process.returncode:
            report["errors"] = plan["errors"] or ["manifest check failed"]
        else:
            profile = plan["profiles"][args.profile]
            report.update(compare(args.root, plan["catalog"], profile, args.archives, args.consumer))
            report["revisions"] = {
                repo: subprocess.check_output(["git", "-C", args.root / repo, "rev-parse", "HEAD"], text=True).strip()
                for repo in plan["repos"]
            }
            report["dirty"] = [
                repo
                for repo in plan["repos"]
                if subprocess.check_output(["git", "-C", args.root / repo, "status", "--porcelain"])
            ]
            report["locks"] = {name: digest(args.consumer / name) for name in ("composer.lock", "package-lock.json")}
    except (OSError, KeyError, TypeError, ValueError, subprocess.CalledProcessError) as exc:
        report["errors"].append(str(exc))
    report["ok"] = not report["errors"]
    print(json.dumps(report, indent=2, ensure_ascii=False))
    return 0 if report["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
