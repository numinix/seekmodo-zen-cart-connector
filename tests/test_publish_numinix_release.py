"""Evidence-gated Numinix publish helper tests."""
from __future__ import annotations

import hashlib
import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "tools"))

import publish_numinix_release as publish  # noqa: E402

COMMIT = "a" * 40
CONNECTOR_SHA = "1" * 64
CHATBOT_SHA = "2" * 64
ZC_VERSIONS = ["2.2.3", "2.2.2", "2.2.1", "2.1.1", "2.1.0"]
NUMINIX_VERSIONS = ZC_VERSIONS[:]
ZENCART_COM_LABELS = [f"v{item}" for item in ZC_VERSIONS]
MANIFEST_LABELS = ["v223", "v222", "v221", "v211", "v210"]


def matrix_decision(key: str, version: str, artifact_sha: str, commit: str = COMMIT) -> dict:
    return {
        "eligible": True,
        "versions": ZC_VERSIONS,
        "numinix_attributes": NUMINIX_VERSIONS,
        "zencart_com_labels": ZENCART_COM_LABELS,
        "manifest_labels": MANIFEST_LABELS,
        "evidence": {
            "artifact_sha256": artifact_sha,
            "plugin_commit_sha": commit,
            "plugin_key": key,
            "plugin_version": version,
        },
    }


class PublishEvidenceValidationTest(unittest.TestCase):
    def setUp(self) -> None:
        self.connector = matrix_decision("Seekmodo", "v1.6.0", CONNECTOR_SHA)
        self.chatbot = matrix_decision("SeekmodoAiChatbot", "v1.1.15", CHATBOT_SHA)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.artifact = self.root / "seekmodo-zen-cart-v1.6.0.zip"
        self.artifact.write_bytes(b"merchant bundle bytes")

    def write_sidecar(self, **overrides) -> dict:
        data = {
            "artifact_type": "merchant_bundle",
            "artifact_sha256": hashlib.sha256(self.artifact.read_bytes()).hexdigest(),
            "repo_check_skipped": False,
            "dirty": False,
            "release_eligible": True,
            "validation_errors": [],
            "plugin_key": "Seekmodo",
            "plugin_version": "v1.6.0",
            "plugin_commit_sha": COMMIT,
            "bundle_declaration": {
                "primary_plugin": "Seekmodo",
                "plugins": ["Seekmodo", "SeekmodoAiChatbot"],
            },
            "bundle_components": {
                "Seekmodo": {
                    "artifact_sha256": CONNECTOR_SHA,
                    "plugin_commit_sha": COMMIT,
                    "plugin_version": "v1.6.0",
                },
                "SeekmodoAiChatbot": {
                    "artifact_sha256": CHATBOT_SHA,
                    "plugin_commit_sha": COMMIT,
                    "plugin_version": "v1.1.15",
                },
            },
            "bundle_comparison": {"compared_files": 4},
        }
        data.update(overrides)
        self.artifact.with_name(self.artifact.name + ".evidence.json").write_text(
            json.dumps(data), encoding="utf-8"
        )
        return data

    def test_component_pair_requires_same_commit_and_claims(self) -> None:
        publish._validate_component_evidence_pair(self.connector, self.chatbot)

        other_commit = matrix_decision("SeekmodoAiChatbot", "v1.1.15", CHATBOT_SHA, commit="0" * 40)
        with self.assertRaises(SystemExit):
            publish._validate_component_evidence_pair(self.connector, other_commit)

        narrower = matrix_decision("SeekmodoAiChatbot", "v1.1.15", CHATBOT_SHA)
        narrower["numinix_attributes"] = ["2.2.3"]
        with self.assertRaises(SystemExit):
            publish._validate_component_evidence_pair(self.connector, narrower)

    def test_exact_artifact_sidecar_binds_bundle_to_both_matrix_artifacts(self) -> None:
        self.write_sidecar()
        artifact, sidecar = publish._validate_exact_release_artifact(
            str(self.artifact), self.connector, self.chatbot
        )

        self.assertEqual(self.artifact.resolve(), artifact)
        self.assertEqual("merchant_bundle", sidecar["artifact_type"])

    def test_exact_artifact_rejects_diagnostic_repo_check(self) -> None:
        self.write_sidecar(repo_check_skipped=True)
        with self.assertRaises(SystemExit):
            publish._validate_exact_release_artifact(str(self.artifact), self.connector, self.chatbot)

    def test_exact_artifact_rejects_stale_component_link(self) -> None:
        sidecar = self.write_sidecar()
        sidecar["bundle_components"]["SeekmodoAiChatbot"]["artifact_sha256"] = "f" * 64
        self.artifact.with_name(self.artifact.name + ".evidence.json").write_text(
            json.dumps(sidecar), encoding="utf-8"
        )
        with self.assertRaises(SystemExit):
            publish._validate_exact_release_artifact(str(self.artifact), self.connector, self.chatbot)

    def test_exact_artifact_rejects_unexpected_bundle_component(self) -> None:
        sidecar = self.write_sidecar()
        sidecar["bundle_components"]["Unexpected"] = {
            "artifact_sha256": "3" * 64,
            "plugin_commit_sha": COMMIT,
            "plugin_version": "v9.9.9",
        }
        self.artifact.with_name(self.artifact.name + ".evidence.json").write_text(
            json.dumps(sidecar), encoding="utf-8"
        )
        with self.assertRaises(SystemExit):
            publish._validate_exact_release_artifact(str(self.artifact), self.connector, self.chatbot)

    def test_existing_tag_at_evidence_commit_is_the_normal_connector_flow(self) -> None:
        original_head = publish._remote_default_head
        original_tag = publish._remote_tag_commit
        try:
            publish._remote_default_head = lambda: ("main", COMMIT)
            publish._remote_tag_commit = lambda tag: (COMMIT, "v" + tag)
            notes = publish._validate_release_point("1.6.0", COMMIT, allow_re_release=False)
            self.assertTrue(any("already points exactly" in note for note in notes))

            publish._remote_tag_commit = lambda tag: ("0" * 40, "v" + tag)
            with self.assertRaises(SystemExit):
                publish._validate_release_point("1.6.0", COMMIT, allow_re_release=False)
        finally:
            publish._remote_default_head = original_head
            publish._remote_tag_commit = original_tag

    def test_legacy_marketplace_drain_is_not_part_of_evidence_gated_flow(self) -> None:
        source = (ROOT / "tools" / "publish_numinix_release.py").read_text(encoding="utf-8")
        self.assertIn("must use --skip-zencart-com", source)
        self.assertNotIn("def _drain_zencart_com", source)
        self.assertNotIn("--drain-numinix-queue", source)


if __name__ == "__main__":
    unittest.main()
