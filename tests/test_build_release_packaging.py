"""Packaging invariants for the Plugins Library remediation build."""
from __future__ import annotations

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
            / "v1.3.115"
            / "catalog"
            / "includes"
            / "library"
            / "Numinix"
            / "SeekmodoSdk"
            / "Search"
            / "MeasurementNormalizer.php"
        )
        self.assertTrue(shipped.is_file(), "MeasurementNormalizer subset must be committed")

    def test_monorepo_resolution_does_not_assume_checkout_depth(self) -> None:
        self.assertIn("def _find_seekmodo_monorepo_root", BUILD)
        self.assertIn("REPO_ROOT.parents", BUILD)


if __name__ == "__main__":
    unittest.main()
