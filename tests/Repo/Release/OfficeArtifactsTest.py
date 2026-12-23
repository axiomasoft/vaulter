"""Contract tests for the offline profile comparison."""

import base64
import hashlib
import io
import json
import sys
import tarfile
import tempfile
import unittest
import zipfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "scripts/release"))
from office_artifacts import check_files, compare, verify_archive_hashes


class OfficeArtifactsTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.archives = self.root / "dist"
        self.app = self.root / "app"
        self.archives.mkdir()
        self.catalog = {}
        self.profile = {"required": [], "forbidden": [], "alternatives": [], "optional": []}
        self.php = "axiomasoft/vaulter-drive"
        self.js = "@vaulter/vue"
        self.dep = "axiomasoft/vaulter-core"
        self.installed = []
        self.add_php(self.dep, {})
        self.add_php(self.php, {self.dep: "self.version"})
        self.add_npm()
        self.catalog[self.php]["source_ranges"] = {self.dep: "self.version"}
        self.catalog[self.php]["tested_ranges"] = {self.dep: "^1.0"}

    def write(self, file, value):
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(json.dumps(value))

    def register(self, name, kind):
        self.catalog[name] = {"kind": kind, "repo": "vaulter", "path": name, "tested_ranges": {}}
        self.profile["required"].append(name)
        return self.root / "vaulter" / name

    def add_php(self, name, deps, version="1.0.1"):
        source = self.register(name, "php")
        manifest = {"name": name, "require": deps}
        self.write(source / "composer.json", manifest)
        self.write(source / "src/example.php", "original")
        bundled = dict(manifest, version=version, require=dict.fromkeys(deps, version))
        with zipfile.ZipFile(self.archives / (source.name + ".zip"), "w") as archive:
            archive.writestr("composer.json", json.dumps(bundled))
            archive.write(source / "src/example.php", "src/example.php")
        checksum = hashlib.sha1(
            (self.archives / (source.name + ".zip")).read_bytes(), usedforsecurity=False
        ).hexdigest()
        self.installed.append({**bundled, "dist": {"type": "zip", "shasum": checksum}, "install-path": "../" + name})
        self.write(self.app / "composer.lock", {"packages": self.installed})
        self.write(self.app / "vendor/composer/installed.json", {"packages": self.installed})
        self.write(self.app / "vendor" / name / "composer.json", bundled)
        self.write(self.app / "vendor" / name / "src/example.php", "original")

    def add_npm(self):
        source = self.register(self.js, "npm")
        manifest = {"name": self.js, "version": "1.0.0"}
        self.write(source / "package.json", manifest)
        self.write(self.app / "node_modules" / self.js / "package.json", manifest)
        with tarfile.open(self.archives / "vue.tgz", "w:gz") as archive:
            content = json.dumps(manifest).encode()
            item = tarfile.TarInfo("package/package.json")
            item.size = len(content)
            archive.addfile(item, io.BytesIO(content))

        checksum = hashlib.sha512((self.archives / "vue.tgz").read_bytes()).digest()
        entry = dict(manifest, integrity="sha512-" + base64.b64encode(checksum).decode())
        self.write(self.app / "package-lock.json", {"packages": {"node_modules/" + self.js: entry}})

    def check(self):
        return compare(self.root, self.catalog, self.profile, self.archives, self.app)

    def test_self_version_is_bound_to_archive_and_tree(self):
        result = self.check()
        self.assertEqual([], result["errors"])
        self.assertEqual("1.0.1", result["packages"][self.php]["version"])
        self.assertEqual(64, len(result["packages"][self.js]["sha256"]))

    def test_reports_both_source_and_tree_drift_with_paths(self):
        self.write(
            self.root / "vaulter" / self.php / "composer.json", {"name": self.php, "require": {self.dep: "^1.0"}}
        )
        self.write(self.app / "node_modules" / self.js / "package.json", {"name": self.js, "version": "1.0.2"})
        errors = self.check()["errors"]
        self.assertTrue(any(self.php in e and "composer.json" in e and self.dep in e for e in errors), errors)
        self.assertTrue(any(self.js in e and "package.json" in e for e in errors), errors)

    def test_reports_mutated_code_missing_archive_and_forbidden_install(self):
        self.write(self.app / "vendor" / self.php / "src/example.php", "replaced")
        (self.archives / "vue.tgz").unlink()
        forbidden = "axiomasoft/vaulter-webhooks"
        self.profile["forbidden"].append(forbidden)
        self.write(self.app / "vendor" / forbidden / "composer.json", {"name": forbidden})
        errors = self.check()["errors"]
        for marker in ["src/example.php", self.js, forbidden]:
            self.assertTrue(any(marker in error for error in errors), errors)

    def test_distinct_patch_in_the_same_self_version_line_is_rejected(self):
        self.installed.pop(0)
        self.profile["required"].remove(self.dep)
        self.add_php(self.dep, {}, "1.0.2")
        self.assertTrue(any("1.0.2" in e and self.php in e for e in self.check()["errors"]))

    def test_composer_rejects_bad_checksum_path_lock_or_dist(self):
        for change, marker in [
            ({"dist": {"type": "zip", "shasum": "0" * 40}}, "shasum"),
            ({"install-path": "../other"}, "install-path"),
            ({"dist": None}, "installed.json"),
        ]:
            with self.subTest(change=change):
                packages = [self.installed[0], {**self.installed[1], **change}]
                self.write(self.app / "vendor/composer/installed.json", {"packages": packages})
                errors = self.check()["errors"]
                self.assertTrue(any(self.php in e and marker in e for e in errors), errors)
        self.write(self.app / "vendor/composer/installed.json", {"packages": self.installed})
        self.write(self.app / "composer.lock", {"packages": [self.installed[0]]})
        self.assertTrue(any(self.php in e and "composer.lock" in e for e in self.check()["errors"]))

    def test_npm_build_must_contain_every_distributed_runtime_file(self):
        for member in ("dist/index.js", "contracts/command.json"):
            with self.subTest(member=member):
                src = self.root / "vaulter" / self.js
                dest = self.app / "node_modules" / self.js
                self.write(dest / member, "stale")
                files = {member: hashlib.sha256((dest / member).read_bytes()).hexdigest()}
                with self.assertRaisesRegex(ValueError, member):
                    check_files(src, dest, files, "npm")
                self.write(src / member, "stale")
                check_files(src, dest, files, "npm")
                self.write(src / member, "updated")
                with self.assertRaisesRegex(ValueError, member):
                    check_files(src, dest, files, "npm")
                (src / member).unlink()
                (dest / member).unlink()

    def test_npm_integrity_and_nested_packages(self):
        lock = self.app / "package-lock.json"
        packages = json.loads(lock.read_text())["packages"]
        packages["node_modules/" + self.js]["integrity"] = "sha512-wrong"
        packages["node_modules/nested/node_modules/@vaulter/unknown"] = {"version": "1.0.0"}
        self.write(lock, {"packages": packages})
        errors = self.check()["errors"]
        self.assertTrue(any("integrity" in e for e in errors), errors)
        self.assertTrue(any("@vaulter/unknown" in e for e in errors), errors)

    def test_alternatives_must_have_exactly_one_executor(self):
        self.profile["alternatives"] = [self.php, self.dep]
        self.assertTrue(any("executor" in e for e in self.check()["errors"]))
        self.profile["alternatives"] = ["absent"]
        self.assertTrue(any("executor" in e for e in self.check()["errors"]))

    def test_wheel_checks_installed_and_source_code(self):
        client = "vaulter-office-client"
        src = self.register(client, "python")
        src.mkdir(parents=True)
        (src / "pyproject.toml").write_text('[project]\nname = "vaulter-office-client"\nversion = "1.0.0"')
        files = {
            "vaulter_office/__init__.py": b"client",
            "vaulter_office_client-1.0.0.dist-info/METADATA": b"Name: vaulter-office-client\nVersion: 1.0.0\n",
        }
        with zipfile.ZipFile(self.archives / "client.whl", "w") as archive:
            for file, data in files.items():
                archive.writestr(file, data)
                dest = self.app / "site-packages" / file
                dest.parent.mkdir(parents=True)
                dest.write_bytes(data)
        source = src / "vaulter_office/__init__.py"
        source.parent.mkdir()
        source.write_bytes(b"client")
        self.assertEqual([], self.check()["errors"])
        source.write_bytes(b"changed")
        self.assertTrue(any("__init__.py" in e for e in self.check()["errors"]))

    def test_missing_and_mismatched_images(self):
        hub = "ghcr.io/axiomasoft/hub"
        self.register(hub, "images").mkdir(parents=True)
        self.assertTrue(any(hub in e for e in self.check()["errors"]))
        self.write(self.archives / "images.json", {hub: "sha256:" + "a" * 64})
        self.write(self.app / "images.json", {hub: "sha256:" + "b" * 64})
        self.assertTrue(any(hub in e for e in self.check()["errors"]))
        self.write(self.app / "images.json", {hub: "sha256:" + "a" * 64})
        self.assertEqual([], self.check()["errors"])

    def test_verify_archive_hashes_stops_on_tampered_archive(self):
        archive = self.archives / "vue.tgz"
        good = hashlib.sha256(archive.read_bytes()).hexdigest()
        self.write(self.archives / "checksums.json", {"vue.tgz": good})
        verify_archive_hashes(self.archives)
        self.write(self.archives / "checksums.json", {"vue.tgz": "0" * 64})
        with self.assertRaisesRegex(ValueError, "archive hash mismatch for vue.tgz"):
            verify_archive_hashes(self.archives)


if __name__ == "__main__":
    unittest.main()
