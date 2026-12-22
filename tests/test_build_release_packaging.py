"""Packaging invariants for the Plugins Library remediation build."""
from __future__ import annotations

import importlib.util
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
BUILD = (ROOT / "tools" / "build_release.py").read_text(encoding="utf-8")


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
            / "v1.3.118"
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
        spec = importlib.util.spec_from_file_location(
            "build_release", ROOT / "tools" / "build_release.py"
        )
        self.assertIsNotNone(spec)
        module = importlib.util.module_from_spec(spec)
        assert spec is not None and spec.loader is not None
        spec.loader.exec_module(module)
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

    def test_monorepo_resolution_does_not_assume_checkout_depth(self) -> None:
        self.assertIn("def _find_seekmodo_monorepo_root", BUILD)
        self.assertIn("REPO_ROOT.parents", BUILD)


if __name__ == "__main__":
    unittest.main()
