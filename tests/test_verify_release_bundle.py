"""Release-bundle identity verification tests."""
from __future__ import annotations

import contextlib
import hashlib
import importlib.util
import io
import json
import tempfile
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
COMMIT = "a" * 40


def load_module():
    spec = importlib.util.spec_from_file_location(
        "verify_release_bundle", ROOT / "tools" / "verify_release_bundle.py"
    )
    if spec is None or spec.loader is None:
        raise AssertionError("cannot load tools/verify_release_bundle.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def write_zip(path: Path, entries: dict[str, bytes]) -> None:
    with zipfile.ZipFile(path, "w") as zf:
        for name, data in entries.items():
            zf.writestr(name, data)


def write_component(
    root: Path,
    key: str,
    version: str,
    files: dict[str, bytes],
) -> Path:
    artifact = root / f"{key}-{version}.zip"
    entries = {
        f"zc_plugins/{key}/{version}/{rel}": data
        for rel, data in files.items()
    }
    entries["README.md"] = b"component readme\n"
    write_zip(artifact, entries)
    sidecar = {
        "artifact_path": str(artifact),
        "artifact_sha256": sha256(artifact),
        "compatibility": {
            "minimum_zc": "2.1.0",
            "zen_cart_versions": ["2.2.3", "2.2.2", "2.2.1", "2.1.1", "2.1.0"],
        },
        "contract_file": f"zctest/{key}.yaml",
        "contract_sha256": "0" * 64,
        "dirty": False,
        "plugin_commit_sha": COMMIT,
        "plugin_key": key,
        "plugin_repo_url": "https://github.com/numinix/seekmodo-zen-cart-connector.git",
        "plugin_version": version,
        "release_eligible": True,
        "validation_errors": [],
        "validation_warnings": [],
    }
    artifact.with_name(artifact.name + ".evidence.json").write_text(
        json.dumps(sidecar), encoding="utf-8"
    )
    return artifact


class VerifyReleaseBundleTest(unittest.TestCase):
    def setUp(self) -> None:
        self.module = load_module()
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.repo = self.root / "repo"
        self.repo.mkdir()
        (self.repo / "release-package.json").write_text(
            json.dumps({
                "schema": 1,
                "zenCartBundle": {
                    "primaryPlugin": "Seekmodo",
                    "plugins": ["Seekmodo", "SeekmodoAiChatbot"],
                },
            }),
            encoding="utf-8",
        )
        self.connector_files = {
            "manifest.php": b"connector manifest\n",
            "catalog/includes/functions/endpoint.php": b"connector code\n",
        }
        self.chatbot_files = {
            "manifest.php": b"chatbot manifest\n",
            "catalog/includes/library/ChatAgent.php": b"chatbot code\n",
        }
        self.connector = write_component(
            self.root, "Seekmodo", "v1.6.0", self.connector_files
        )
        self.chatbot = write_component(
            self.root, "SeekmodoAiChatbot", "v1.1.15", self.chatbot_files
        )

    def bundle_entries(self) -> dict[str, bytes]:
        entries = {
            "README.html": b"<html>readme</html>\n",
            "license.txt": b"GPL\n",
            "assets/styles.css": b"body{}\n",
        }
        for key, version, files in [
            ("Seekmodo", "v1.6.0", self.connector_files),
            ("SeekmodoAiChatbot", "v1.1.15", self.chatbot_files),
        ]:
            entries.update({
                f"zc_plugins/{key}/{version}/{rel}": data
                for rel, data in files.items()
            })
        return entries

    def run_verify(self, bundle: Path) -> int:
        return self.module.main([
            "--bundle", str(bundle),
            "--component", f"Seekmodo={self.connector}",
            "--component", f"SeekmodoAiChatbot={self.chatbot}",
            "--repo", str(self.repo),
            "--skip-repo-check",
        ])

    def test_matching_bundle_writes_exact_release_identity_sidecar(self) -> None:
        bundle = self.root / "seekmodo-zen-cart-v1.6.0.zip"
        write_zip(bundle, self.bundle_entries())

        self.assertEqual(0, self.run_verify(bundle))

        sidecar = bundle.with_name(bundle.name + ".evidence.json")
        evidence = json.loads(sidecar.read_text(encoding="utf-8"))
        self.assertEqual("merchant_bundle", evidence["artifact_type"])
        self.assertEqual("Seekmodo", evidence["plugin_key"])
        self.assertEqual("v1.6.0", evidence["plugin_version"])
        self.assertEqual(COMMIT, evidence["plugin_commit_sha"])
        self.assertEqual(sha256(bundle), evidence["artifact_sha256"])
        self.assertTrue(evidence["release_eligible"])
        self.assertFalse(evidence["dirty"])
        self.assertEqual(4, evidence["bundle_comparison"]["compared_files"])
        self.assertEqual(
            ["Seekmodo", "SeekmodoAiChatbot"],
            evidence["bundle_declaration"]["plugins"],
        )
        self.assertEqual(
            len(self.connector_files),
            evidence["bundle_components"]["Seekmodo"]["matrix_component_file_count"],
        )
        self.assertTrue(evidence["repo_check_skipped"])

    def test_one_changed_plugin_byte_fails_closed(self) -> None:
        entries = self.bundle_entries()
        entries["zc_plugins/Seekmodo/v1.6.0/catalog/includes/functions/endpoint.php"] = b"changed\n"
        bundle = self.root / "bundle.zip"
        write_zip(bundle, entries)

        self.assertEqual(2, self.run_verify(bundle))
        self.assertFalse(bundle.with_name(bundle.name + ".evidence.json").exists())

    def test_crlf_working_tree_mismatch_names_the_release_checkout_cause(self) -> None:
        entries = self.bundle_entries()
        rel = "zc_plugins/Seekmodo/v1.6.0/catalog/includes/functions/endpoint.php"
        entries[rel] = entries[rel].replace(b"\n", b"\r\n")
        bundle = self.root / "bundle.zip"
        write_zip(bundle, entries)
        stderr = io.StringIO()

        with contextlib.redirect_stderr(stderr):
            result = self.run_verify(bundle)

        self.assertEqual(2, result)
        self.assertIn("core.autocrlf=false", stderr.getvalue())

    def test_missing_component_file_fails_closed(self) -> None:
        entries = self.bundle_entries()
        del entries["zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/ChatAgent.php"]
        bundle = self.root / "bundle.zip"
        write_zip(bundle, entries)

        self.assertEqual(2, self.run_verify(bundle))

    def test_duplicate_zip_entries_fail_closed(self) -> None:
        bundle = self.root / "bundle.zip"
        with zipfile.ZipFile(bundle, "w") as zf:
            for name, data in self.bundle_entries().items():
                zf.writestr(name, data)
            zf.writestr("README.html", b"duplicate\n")

        self.assertEqual(2, self.run_verify(bundle))

    def test_development_entries_fail_closed(self) -> None:
        entries = self.bundle_entries()
        entries["release-package.json"] = b"{}\n"
        bundle = self.root / "bundle.zip"
        write_zip(bundle, entries)

        self.assertEqual(2, self.run_verify(bundle))

    def test_wrong_component_set_fails_closed(self) -> None:
        bundle = self.root / "bundle.zip"
        write_zip(bundle, self.bundle_entries())
        result = self.module.main([
            "--bundle", str(bundle),
            "--component", f"Seekmodo={self.connector}",
            "--repo", str(self.repo),
            "--skip-repo-check",
        ])

        self.assertEqual(2, result)

    def test_stale_component_sidecar_hash_fails_closed(self) -> None:
        sidecar = self.connector.with_name(self.connector.name + ".evidence.json")
        data = json.loads(sidecar.read_text(encoding="utf-8"))
        data["artifact_sha256"] = "f" * 64
        sidecar.write_text(json.dumps(data), encoding="utf-8")
        bundle = self.root / "bundle.zip"
        write_zip(bundle, self.bundle_entries())

        self.assertEqual(2, self.run_verify(bundle))


if __name__ == "__main__":
    unittest.main()
