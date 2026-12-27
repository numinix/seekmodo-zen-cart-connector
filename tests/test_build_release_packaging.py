"""Packaging invariants for the Plugins Library remediation build."""
from __future__ import annotations

import importlib.util
import json
import tempfile
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
BUILD = (ROOT / "tools" / "build_release.py").read_text(encoding="utf-8")


def load_build_module():
    spec = importlib.util.spec_from_file_location(
        "build_release", ROOT / "tools" / "build_release.py"
    )
    if spec is None or spec.loader is None:
        raise AssertionError("cannot load tools/build_release.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class BuildReleasePackagingTest(unittest.TestCase):
    def test_release_build_never_vendors_updater_trust_root(self) -> None:
        self.assertNotIn("def vendor_public_key(", BUILD)
        self.assertNotIn("vendor_public_key(", BUILD)
        self.assertIn("signing keys are never vendored", BUILD)
        self.assertIn('version_dir / "admin" / "release-signing.pub"', BUILD)
        self.assertIn("vendored_pub.unlink()", BUILD)

    def test_signing_is_distribution_provenance_not_plugin_update_control(self) -> None:
        self.assertIn("release-provenance verification", BUILD)
        self.assertNotIn("Sprint 4 in-plugin auto-update", BUILD)
        self.assertNotIn("in-plugin auto-update verifier", BUILD)
        self.assertNotIn("tenant.snapshot field", BUILD)

    def test_sdk_subset_is_deterministic_and_php74_bounded(self) -> None:
        self.assertIn('Path("Search") / "MeasurementNormalizer.php"', BUILD)
        self.assertNotIn("composer install", BUILD)
        self.assertNotIn("def _copy_sdk_tree", BUILD)
        shipped = (
            ROOT
            / "zc_plugins"
            / "Seekmodo"
            / "v1.6.0"
            / "catalog"
            / "includes"
            / "library"
            / "Numinix"
            / "SeekmodoSdk"
            / "Search"
            / "MeasurementNormalizer.php"
        )
        self.assertTrue(shipped.is_file(), "MeasurementNormalizer subset must be committed")

    def test_packaged_readme_strips_external_font_links(self) -> None:
        module = load_build_module()
        sample = """<head>
  <link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">
  <link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>
  <link href=\"https://fonts.googleapis.com/css2?family=Inter:wght@400&display=swap\" rel=\"stylesheet\">
  <link href=\"assets/styles.css\" rel=\"stylesheet\">
</head>
<footer>&copy; 2026 Numinix Web Development Ltd. All rights reserved.</footer>
"""
        with tempfile.TemporaryDirectory() as tmp:
            readme = Path(tmp) / "README.html"
            readme.write_text(sample, encoding="utf-8")
            module.strip_external_font_links(readme)
            module.normalize_packaged_readme_license(readme)
            rendered = readme.read_text(encoding="utf-8")
        self.assertNotIn("fonts.googleapis.com", rendered)
        self.assertNotIn("fonts.gstatic.com", rendered)
        self.assertIn("assets/styles.css", rendered)
        self.assertNotIn("All rights reserved", rendered)
        self.assertIn("Distributed under GPL v2", rendered)
        self.assertIn("license.txt", rendered)

    def test_packaged_readme_substitutes_version_placeholders(self) -> None:
        module = load_build_module()
        with tempfile.TemporaryDirectory() as tmp:
            readme = Path(tmp) / "README.html"
            readme.write_text(
                "<pre><code>curl -fLO https://seekmodo.com/plugins/seekmodo-zen-cart-{{VERSION}}.zip</code></pre>",
                encoding="utf-8",
            )
            module.substitute_version_placeholders(readme, "v1.4.0")
            rendered = readme.read_text(encoding="utf-8")
        self.assertIn("seekmodo-zen-cart-v1.4.0.zip", rendered)
        self.assertNotIn("{{VERSION}}", rendered)

    def test_release_build_fails_closed_without_bundled_chatbot(self) -> None:
        self.assertNotIn("zip is search-only", BUILD)
        self.assertIn("must not be", BUILD)
        self.assertIn("published as a search-only zip", BUILD)
        self.assertIn("validate_release_zip(zip_path, version_str", BUILD)

    def test_release_package_manifest_matches_repository_bundle(self) -> None:
        module = load_build_module()
        self.assertEqual(
            module.validate_release_package_manifest(),
            ["Seekmodo", "SeekmodoAiChatbot"],
        )
        self.assertIn("validate_release_package_manifest()", BUILD)

    def test_release_package_manifest_rejects_undeclared_plugin_root(self) -> None:
        module = load_build_module()
        original_root = module.ZC_PLUGINS_ROOT
        original_json = module.RELEASE_PACKAGE_JSON
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for key in ("Seekmodo", "OtherPlugin"):
                versioned = root / "zc_plugins" / key / "v1.0.0"
                versioned.mkdir(parents=True)
                (versioned / "manifest.php").write_text("<?php return [];")
            declaration = root / "release-package.json"
            declaration.write_text(json.dumps({
                "schema": 1,
                "zenCartBundle": {
                    "primaryPlugin": "Seekmodo",
                    "plugins": ["Seekmodo"],
                },
            }), encoding="utf-8")
            module.ZC_PLUGINS_ROOT = root / "zc_plugins"
            module.RELEASE_PACKAGE_JSON = declaration
            try:
                with self.assertRaises(RuntimeError) as raised:
                    module.validate_release_package_manifest()
            finally:
                module.ZC_PLUGINS_ROOT = original_root
                module.RELEASE_PACKAGE_JSON = original_json
        self.assertIn("does not match zc_plugins roots", str(raised.exception))

    def write_contract_zip(self, zip_path: Path, *, include_chatbot: bool, placeholder: bool = False) -> None:
        version = "{{VERSION}}" if placeholder else "v1.4.0"
        with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as zf:
            zf.writestr("zc_plugins/Seekmodo/v1.4.0/manifest.php", "<?php return [];")
            if include_chatbot:
                zf.writestr("zc_plugins/SeekmodoAiChatbot/v1.1.11/manifest.php", "<?php return [];")
            zf.writestr("README.html", f"<pre>seekmodo-zen-cart-{version}.zip</pre>")
            zf.writestr("license.txt", "GPL v2")

    def test_validate_release_zip_rejects_missing_chatbot(self) -> None:
        module = load_build_module()
        with tempfile.TemporaryDirectory() as tmp:
            zip_path = Path(tmp) / "release.zip"
            self.write_contract_zip(zip_path, include_chatbot=False)
            with self.assertRaises(RuntimeError) as raised:
                module.validate_release_zip(
                    zip_path,
                    "v1.4.0",
                    chatbot_version="v1.1.11",
                    require_docs=True,
                )
        self.assertIn("zc_plugins/SeekmodoAiChatbot/v1.1.11/manifest.php", str(raised.exception))

    def test_validate_release_zip_rejects_unrendered_placeholders(self) -> None:
        module = load_build_module()
        with tempfile.TemporaryDirectory() as tmp:
            zip_path = Path(tmp) / "release.zip"
            self.write_contract_zip(zip_path, include_chatbot=True, placeholder=True)
            with self.assertRaises(RuntimeError) as raised:
                module.validate_release_zip(
                    zip_path,
                    "v1.4.0",
                    chatbot_version="v1.1.11",
                    require_docs=True,
                )
        self.assertIn("unrendered template placeholder", str(raised.exception))
        self.assertIn("{{VERSION}}", str(raised.exception))

    def test_validate_release_zip_accepts_complete_rendered_package(self) -> None:
        module = load_build_module()
        with tempfile.TemporaryDirectory() as tmp:
            zip_path = Path(tmp) / "release.zip"
            self.write_contract_zip(zip_path, include_chatbot=True, placeholder=False)
            module.validate_release_zip(
                zip_path,
                "v1.4.0",
                chatbot_version="v1.1.11",
                require_docs=True,
            )

    def test_monorepo_resolution_does_not_assume_checkout_depth(self) -> None:
        self.assertIn("def _find_seekmodo_monorepo_root", BUILD)
        self.assertIn("REPO_ROOT.parents", BUILD)


if __name__ == "__main__":
    unittest.main()
