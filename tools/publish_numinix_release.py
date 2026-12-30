r"""Publish a Seekmodo Zen Cart connector release to Numinix.com via the /mcp/ API.

Numinix.com packages free plugins through Numinix\PluginRelease\Releaser
(clone repo → tag → zip → free_download_manager). The releaser creates and
pushes the server-side tag at the origin default-branch HEAD, so this helper
refuses to publish unless that HEAD exactly matches the zctest evidence.

The connector repository has two zctest contracts. Numinix product identity
and release versioning are driven by the primary Seekmodo contract; the
bundled chatbot still needs its own passing matrix before release.

Usage (from repo root, after the exact evidenced candidate is merged to the
origin default branch, both matrix summaries exist, and the merchant bundle has
been verified with tools/verify_release_bundle.py):

    python tools/publish_numinix_release.py --tag v1.6.0 \
      --matrix-summary C:/path/to/connector-matrix-summary.json \
      --chatbot-matrix-summary C:/path/to/chatbot-matrix-summary.json \
      --artifact C:/path/to/seekmodo-zen-cart-v1.6.0.zip \
      --skip-zencart-com --dry-run

Environment:
    NUMINIX_MCP_BEARER — Bearer token (see numinix.com-local/config/
    server-access.local.json → mcp_plugin_release.bearer_token)
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_PRODUCTS_ID = 2044
DEFAULT_ENDPOINT = "https://www.numinix.com/mcp/"
CONFIG_CANDIDATES = [
    Path(os.environ.get("NUMINIX_LOCAL_CONFIG", "")),
    Path("C:/Users/Jeff Lew/Repositories/Clients/NX/numinix.com-local/config/server-access.local.json"),
    Path.home() / "Repositories/Clients/NX/numinix.com-local/config/server-access.local.json",
]
ZCTEST_CLI_CANDIDATES = [
    Path(os.environ.get("ZCTEST_CLI", "")),
    REPO_ROOT.parent / "zc-plugin-testbed" / "zctest_cli.py",
    REPO_ROOT.parent / "zc-plugin-testbed-nx6251" / "zctest_cli.py",
    Path.home() / "Repositories" / "Plugins" / "zc-plugin-testbed" / "zctest_cli.py",
    Path("C:/Users/Jeff Lew/Repositories/Plugins/zc-plugin-testbed/zctest_cli.py"),
]
DEFAULT_ZCTEST_CONTRACT = "zctest/Seekmodo.yaml"
DEFAULT_CHATBOT_ZCTEST_CONTRACT = "zctest/SeekmodoAiChatbot.yaml"


def _load_bearer() -> str:
    token = os.environ.get("NUMINIX_MCP_BEARER", "").strip()
    if token:
        return token
    for path in CONFIG_CANDIDATES:
        if not path or not path.is_file():
            continue
        try:
            data = json.loads(path.read_text(encoding="utf-8"))
            token = (data.get("mcp_plugin_release") or {}).get("bearer_token", "")
            if token:
                return token.strip()
        except Exception:
            continue
    raise SystemExit(
        "NUMINIX_MCP_BEARER not set and server-access.local.json not found."
    )


def _normalize_tag(raw: str) -> str:
    raw = raw.strip()
    if raw.startswith("v"):
        raw = raw[1:]
    if not re.fullmatch(r"\d+\.\d+\.\d+", raw):
        raise SystemExit(f"Invalid tag {raw!r}; expected vX.Y.Z or X.Y.Z")
    return raw


def _version_heading(line: str, tag: str) -> bool:
    """True for `## v1.2.3 …` or `## [1.2.3] …`, not a longer version."""
    return re.match(
        rf"^## (?:\[)?v?{re.escape(tag)}(?:\])?(?:\s|$)",
        line,
    ) is not None


def changelog_release_notes(text: str, tag: str) -> str:
    """Merchant notes for one version: every bullet under that h2.

    Stops at the next `## ` heading. `### Changed` stays inside the
    section. The previous splitter used str.split('##'), which treated
    `###` as the end and then published the placeholder `Release X.Y.Z`.
    """
    lines = text.splitlines()
    start = None
    for i, line in enumerate(lines):
        if _version_heading(line, tag):
            start = i + 1
            break
    if start is None:
        raise SystemExit(
            f"CHANGELOG.md has no ## heading for {tag}. "
            "Add that version section before publishing. "
            f"Refusing placeholder 'Release {tag}'."
        )
    body: list[str] = []
    bullet: str | None = None

    def flush() -> None:
        nonlocal bullet
        if bullet:
            body.append(re.sub(r"\s+", " ", bullet).strip())
            bullet = None

    for line in lines[start:]:
        if re.match(r"^## (?!#)", line):
            break
        stripped = line.strip()
        if not stripped:
            flush()
            continue
        heading = re.match(r"^###\s+(.+)$", stripped)
        if heading:
            flush()
            body.append(heading.group(1).strip())
            continue
        if stripped.startswith("- "):
            flush()
            bullet = stripped[2:].replace("**", "")
            continue
        if bullet is not None:
            bullet += " " + stripped.replace("**", "")
            continue
    flush()
    notes = "\n".join(body).strip()
    if not notes:
        raise SystemExit(
            f"CHANGELOG.md section for {tag} has no release notes. "
            f"Refusing placeholder 'Release {tag}'."
        )
    return notes


def _reject_placeholder(description: str, tag: str) -> str:
    if re.fullmatch(rf"Release {re.escape(tag)}", description.strip()):
        raise SystemExit(
            f"Refusing placeholder description 'Release {tag}'. "
            "Pass the CHANGELOG notes, or omit --description to use them."
        )
    return description


def _default_description(tag: str) -> str:
    changelog = REPO_ROOT / "CHANGELOG.md"
    if not changelog.is_file():
        raise SystemExit(
            "CHANGELOG.md is missing. "
            f"Refusing placeholder 'Release {tag}'."
        )
    return changelog_release_notes(
        changelog.read_text(encoding="utf-8"),
        tag,
    )


def _mcp_call(endpoint: str, bearer: str, tool: str, arguments: dict) -> dict:
    payload = {
        "jsonrpc": "2.0",
        "id": 1,
        "method": "tools/call",
        "params": {"name": tool, "arguments": arguments},
    }
    body = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        endpoint,
        data=body,
        headers={
            "Authorization": f"Bearer {bearer}",
            "Content-Type": "application/json",
            "User-Agent": "NuminixReleaseBot/1.0",
            "Accept": "application/json",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=300) as resp:
            return json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode("utf-8", errors="replace")
        raise SystemExit(f"MCP HTTP {exc.code}: {detail}") from exc


def _git_output(args: list[str], check: bool = True) -> str:
    proc = subprocess.run(
        ["git", *args],
        cwd=REPO_ROOT,
        text=True,
        capture_output=True,
        check=False,
    )
    if check and proc.returncode != 0:
        detail = (proc.stderr or proc.stdout).strip()[-1000:]
        raise SystemExit(f"git {' '.join(args)} failed: {detail}")
    return proc.stdout.strip()


def _remote_default_head() -> tuple[str, str]:
    out = _git_output(["ls-remote", "--symref", "origin", "HEAD"])
    branch = ""
    sha = ""
    for line in out.splitlines():
        if line.startswith("ref:") and line.endswith("	HEAD"):
            branch = line.split("refs/heads/")[-1].split("	", 1)[0]
        elif line.endswith("	HEAD") and not line.startswith("ref:"):
            sha = line.split("	", 1)[0].strip()
    if not branch or not sha:
        raise SystemExit("could not determine origin default branch HEAD with git ls-remote")
    return branch, sha


def _remote_tag_commit(tag: str) -> tuple[str, str] | None:
    patterns = [
        f"refs/tags/{tag}",
        f"refs/tags/{tag}^{{}}",
        f"refs/tags/v{tag}",
        f"refs/tags/v{tag}^{{}}",
    ]
    proc = subprocess.run(
        ["git", "ls-remote", "--tags", "origin", *patterns],
        cwd=REPO_ROOT,
        text=True,
        capture_output=True,
        check=False,
    )
    if proc.returncode != 0:
        detail = (proc.stderr or proc.stdout).strip()[-1000:]
        raise SystemExit(f"git ls-remote tag check failed: {detail}")

    def pick(prefix: str) -> str | None:
        direct = None
        peeled = None
        for line in proc.stdout.splitlines():
            parts = line.strip().split("	", 1)
            if len(parts) != 2:
                continue
            sha, ref = parts
            if ref == f"refs/tags/{prefix}{tag}":
                direct = sha.strip()
            elif ref == f"refs/tags/{prefix}{tag}^{{}}":
                peeled = sha.strip()
        return peeled or direct

    plain = pick("")
    legacy_v = pick("v")
    if plain and legacy_v and plain != legacy_v:
        raise SystemExit(
            f"Both remote tags {tag} and v{tag} exist and point to different commits "
            f"({plain} vs {legacy_v}); resolve that ambiguity before publishing."
        )
    commit = plain or legacy_v
    if not commit:
        return None
    return commit, (tag if plain else "v" + tag)


def _validate_release_point(tag: str, evidence_commit: str, allow_re_release: bool) -> list[str]:
    notes: list[str] = []
    if not re.fullmatch(r"[0-9a-f]{40}", evidence_commit):
        raise SystemExit("zctest evidence does not contain a full plugin commit SHA")
    branch, remote_head = _remote_default_head()
    if remote_head != evidence_commit:
        raise SystemExit(
            "The evidenced commit is not the current origin default-branch HEAD that "
            "the Numinix releaser will tag/package:\n"
            f"  origin {branch}: {remote_head}\n"
            f"  evidence:        {evidence_commit}\n"
            "Merge exactly the evidenced candidate (without additional changes), rerun "
            "the matrix if anything else lands, and retry."
        )
    notes.append(f"origin default branch {branch} HEAD exactly matches evidence ({remote_head})")
    existing = _remote_tag_commit(tag)
    if existing:
        existing_tag, existing_ref = existing
        if existing_tag == evidence_commit:
            notes.append(f"remote tag {existing_ref} already points exactly at the evidenced commit")
        elif not allow_re_release:
            raise SystemExit(
                f"Remote tag {existing_ref} already exists at commit {existing_tag}, not the evidenced commit "
                f"{evidence_commit}. Refusing an implicit same-version re-release. Use a new patch/minor version, "
                "or pass --re-release only when replacing that release is intentional."
            )
        else:
            notes.append(f"deliberate re-release: existing remote tag {existing_ref} points at {existing_tag}; releaser will recreate it at {evidence_commit}")
    else:
        notes.append(f"remote tag {tag} does not exist yet")
    return notes


def _find_zctest_cli() -> Path | None:
    for path in ZCTEST_CLI_CANDIDATES:
        if path and path.is_file():
            return path
    return None


def _load_release_evidence(matrix_summary: str | None, contract: str, label: str) -> dict:
    cli = _find_zctest_cli()
    if cli is None:
        raise SystemExit(
            "zctest CLI not found. Clone numinix/zc-plugin-testbed beside this repo "
            "or set ZCTEST_CLI before publishing."
        )
    if not matrix_summary:
        raise SystemExit(
            f"Missing {label}. Run a clean pre-release matrix first, for example: "
            f"python zctest_cli.py run-matrix <this-repo> --contract {contract} "
            "--test-mode release_candidate --require-configured"
        )
    cmd = [
        sys.executable,
        str(cli),
        "release-evidence",
        str(REPO_ROOT),
        "--matrix-summary",
        matrix_summary,
        "--contract",
        contract,
    ]
    proc = subprocess.run(cmd, text=True, capture_output=True, check=False)
    try:
        decision = json.loads(proc.stdout)
    except json.JSONDecodeError:
        detail = (proc.stderr or proc.stdout).strip()[-2000:]
        raise SystemExit("zctest release evidence validation did not return JSON: " + detail)
    errors = [str(item) for item in decision.get("errors") or []]
    if proc.returncode != 0 or not decision.get("eligible"):
        raise SystemExit(
            f"zctest {label} release evidence is missing, stale, or incomplete:\n- "
            + "\n- ".join(errors or [proc.stderr.strip()[-1000:]])
            + "\nRemediation: commit the exact candidate state, run the full release_candidate matrix, "
            + "and pass its matrix-summary.json to this script."
        )
    return decision


def _sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def _evidence_identity(decision: dict) -> dict:
    identity = decision.get("evidence") or {}
    if not isinstance(identity, dict):
        raise SystemExit("zctest release evidence lacks an evidence identity object")
    return identity


def _validate_component_evidence_pair(connector: dict, chatbot: dict) -> None:
    connector_identity = _evidence_identity(connector)
    chatbot_identity = _evidence_identity(chatbot)
    if connector_identity.get("plugin_key") != "Seekmodo":
        raise SystemExit(f"primary matrix evidence is for {connector_identity.get('plugin_key')}, not Seekmodo")
    if chatbot_identity.get("plugin_key") != "SeekmodoAiChatbot":
        raise SystemExit(f"chatbot matrix evidence is for {chatbot_identity.get('plugin_key')}, not SeekmodoAiChatbot")
    connector_commit = str(connector_identity.get("plugin_commit_sha") or "")
    chatbot_commit = str(chatbot_identity.get("plugin_commit_sha") or "")
    if connector_commit != chatbot_commit:
        raise SystemExit(
            "connector and chatbot matrix evidence are not for the same plugin commit: "
            f"connector={connector_commit} chatbot={chatbot_commit}"
        )
    for field in ["versions", "numinix_attributes", "zencart_com_labels", "manifest_labels"]:
        if connector.get(field) != chatbot.get(field):
            raise SystemExit(
                f"connector and chatbot release evidence derive different {field}: "
                f"connector={connector.get(field)} chatbot={chatbot.get(field)}. "
                "Both bundled plugins must pass the same contiguous compatibility claim."
            )


def _load_exact_artifact_sidecar(artifact: Path) -> dict:
    sidecar = artifact.with_name(artifact.name + ".evidence.json")
    if not sidecar.is_file():
        raise SystemExit(
            f"exact artifact evidence sidecar is required: {sidecar}. "
            "Run tools/verify_release_bundle.py after building the merchant bundle."
        )
    try:
        data = json.loads(sidecar.read_text(encoding="utf-8"))
    except Exception as exc:
        raise SystemExit(f"exact artifact evidence sidecar is not valid JSON: {sidecar}: {exc}") from exc
    if not isinstance(data, dict):
        raise SystemExit(f"exact artifact evidence sidecar must contain a JSON object: {sidecar}")
    return data


def _validate_exact_release_artifact(raw_path: str | None, connector: dict, chatbot: dict) -> tuple[Path, dict]:
    if not raw_path:
        raise SystemExit(
            "Missing --artifact. Build the merchant bundle and prove it with "
            "tools/verify_release_bundle.py before publishing."
        )
    artifact = Path(raw_path).expanduser().resolve()
    if not artifact.is_file():
        raise SystemExit(f"exact merchant bundle artifact not found: {artifact}")
    sidecar = _load_exact_artifact_sidecar(artifact)
    actual_sha = _sha256_file(artifact)
    expected_sha = str(sidecar.get("artifact_sha256") or "").lower()
    if actual_sha != expected_sha:
        raise SystemExit(f"merchant bundle hash differs from its evidence sidecar: local={actual_sha} sidecar={expected_sha}")
    if sidecar.get("artifact_type") != "merchant_bundle":
        raise SystemExit("exact artifact evidence is not a verified merchant_bundle sidecar")
    if sidecar.get("repo_check_skipped") is not False:
        raise SystemExit("merchant bundle evidence was produced with --skip-repo-check and cannot support a release")
    if sidecar.get("dirty") is not False or sidecar.get("release_eligible") is not True:
        raise SystemExit("merchant bundle evidence is not clean release-eligible evidence")
    if sidecar.get("validation_errors"):
        raise SystemExit(f"merchant bundle evidence carries validation errors: {sidecar.get('validation_errors')}")

    connector_identity = _evidence_identity(connector)
    for field in ["plugin_key", "plugin_version", "plugin_commit_sha"]:
        if str(sidecar.get(field) or "") != str(connector_identity.get(field) or ""):
            raise SystemExit(
                f"merchant bundle {field} {sidecar.get(field)} does not match connector matrix evidence "
                f"{connector_identity.get(field)}"
            )

    declaration = sidecar.get("bundle_declaration") or {}
    declared_plugins = declaration.get("plugins") if isinstance(declaration, dict) else None
    if not isinstance(declaration, dict) or declaration.get("primary_plugin") != "Seekmodo" or sorted(declared_plugins or []) != ["Seekmodo", "SeekmodoAiChatbot"]:
        raise SystemExit("merchant bundle evidence does not declare exactly the Seekmodo plus SeekmodoAiChatbot bundle")

    components = sidecar.get("bundle_components") or {}
    if not isinstance(components, dict):
        raise SystemExit("merchant bundle evidence lacks bundle_components")
    if sorted(components) != ["Seekmodo", "SeekmodoAiChatbot"]:
        raise SystemExit("merchant bundle evidence components are not exactly Seekmodo and SeekmodoAiChatbot")
    expectations = [
        ("Seekmodo", connector),
        ("SeekmodoAiChatbot", chatbot),
    ]
    for key, decision in expectations:
        component = components.get(key) or {}
        identity = _evidence_identity(decision)
        if not isinstance(component, dict):
            raise SystemExit(f"merchant bundle evidence lacks component {key}")
        for field in ["artifact_sha256", "plugin_commit_sha", "plugin_version"]:
            if str(component.get(field) or "") != str(identity.get(field) or ""):
                raise SystemExit(
                    f"merchant bundle component {key} {field} {component.get(field)} does not match "
                    f"matrix evidence {identity.get(field)}"
                )
    comparison = sidecar.get("bundle_comparison") or {}
    try:
        compared_files = int(comparison.get("compared_files") or 0) if isinstance(comparison, dict) else 0
    except (TypeError, ValueError):
        compared_files = 0
    if compared_files <= 0:
        raise SystemExit("merchant bundle evidence does not record a positive byte-for-byte comparison")
    return artifact, sidecar


def _set_plugin_versions(endpoint: str, bearer: str, products_id: int, versions: list[str]) -> None:
    result = _mcp_call(endpoint, bearer, "set_plugin_versions", {"products_id": products_id, "versions": versions})
    if result.get("error"):
        raise SystemExit(f"set_plugin_versions failed: {json.dumps(result)}")
    inner = result.get("result") or {}
    if inner.get("isError"):
        raise SystemExit(f"set_plugin_versions error: {json.dumps(inner)}")


def _fetch_plugin_versions(endpoint: str, bearer: str, products_id: int) -> list[str]:
    """Exact Version attribute values currently on the product (MCP-required)."""
    result = _mcp_call(
        endpoint, bearer, "get_plugin_versions", {"products_id": products_id}
    )
    if result.get("error"):
        raise SystemExit(f"get_plugin_versions failed: {json.dumps(result)}")
    inner = result.get("result") or {}
    if inner.get("isError"):
        raise SystemExit(f"get_plugin_versions error: {json.dumps(inner)}")
    structured = inner.get("structuredContent") or {}
    versions = structured.get("current_versions") or structured.get("versions") or []
    if not isinstance(versions, list) or not versions:
        raise SystemExit(
            "get_plugin_versions returned no versions; "
            f"structured={json.dumps(structured)[:500]}"
        )
    return [str(v) for v in versions]


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--tag", required=True, help="Release tag (vX.Y.Z or X.Y.Z)")
    ap.add_argument("--products-id", type=int, default=DEFAULT_PRODUCTS_ID)
    ap.add_argument("--endpoint", default=DEFAULT_ENDPOINT)
    ap.add_argument("--description", default=None)
    ap.add_argument("--versions", nargs="+", default=None, help="expected Version attributes; must exactly match zctest evidence")
    ap.add_argument("--matrix-summary", default=os.environ.get("ZCTEST_MATRIX_SUMMARY"), help="Seekmodo connector matrix-summary.json evidence")
    ap.add_argument("--chatbot-matrix-summary", default=os.environ.get("ZCTEST_CHATBOT_MATRIX_SUMMARY"), help="SeekmodoAiChatbot matrix-summary.json evidence")
    ap.add_argument("--artifact", default=os.environ.get("SEEKMODO_RELEASE_ARTIFACT"), help="exact verified merchant bundle zip")
    ap.add_argument("--contract", default=os.environ.get("ZCTEST_CONTRACT", DEFAULT_ZCTEST_CONTRACT), help="primary zctest contract used for release evidence")
    ap.add_argument("--chatbot-contract", default=os.environ.get("ZCTEST_CHATBOT_CONTRACT", DEFAULT_CHATBOT_ZCTEST_CONTRACT), help="bundled chatbot zctest contract used for release evidence")
    ap.add_argument("--skip-zencart-com", action="store_true", help="required; the exact artifact is submitted later by submit_exact_marketplace_release.py")
    ap.add_argument("--re-release", action="store_true", help="intentionally allow the server-side same-version tag re-release path")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()

    tag = _normalize_tag(args.tag)
    description = _reject_placeholder(
        args.description or _default_description(tag),
        tag,
    )
    if not args.skip_zencart_com:
        raise SystemExit(
            "Evidence-gated connector releases must use --skip-zencart-com. "
            "After the Numinix download is corrected with sync_exact_release_artifact.py, "
            "submit the exact merchant bundle with submit_exact_marketplace_release.py."
        )
    evidence = _load_release_evidence(args.matrix_summary, str(args.contract), "--matrix-summary")
    chatbot_evidence = _load_release_evidence(args.chatbot_matrix_summary, str(args.chatbot_contract), "--chatbot-matrix-summary")
    _validate_component_evidence_pair(evidence, chatbot_evidence)
    artifact, artifact_evidence = _validate_exact_release_artifact(args.artifact, evidence, chatbot_evidence)
    evidence_identity = evidence.get("evidence") or {}
    expected_plugin_version = str(evidence_identity.get("plugin_version") or "").lstrip("v")
    if expected_plugin_version and tag != expected_plugin_version:
        raise SystemExit(
            f"Release tag v{tag} does not match evidenced plugin version "
            f"{evidence_identity.get('plugin_version')}; rerun the matrix for the tag being published."
        )
    evidence_versions = [str(item) for item in evidence.get("numinix_attributes") or []]
    if not evidence_versions:
        raise SystemExit("zctest evidence did not derive any Numinix Version attributes")
    if args.versions and [str(item) for item in args.versions] != evidence_versions:
        raise SystemExit(
            "Manual --versions do not exactly match zctest evidence: "
            f"manual={args.versions} evidence={evidence_versions}. "
            "Fix or narrow the tested matrix; do not trim versions at publish time."
        )
    versions = evidence_versions
    release_point_notes = _validate_release_point(tag, str(evidence_identity.get("plugin_commit_sha") or ""), bool(args.re_release))

    print("== Exact zctest-derived version claims ==")
    print(f"  evidence run:      {evidence_identity.get('matrix_run_id')}")
    print(f"  commit:            {evidence_identity.get('plugin_commit_sha')}")
    print(f"  artifact sha256:   {evidence_identity.get('artifact_sha256')}")
    print(f"  chatbot artifact:  {_evidence_identity(chatbot_evidence).get('artifact_sha256')}")
    print(f"  merchant bundle:   {artifact}")
    print(f"  bundle sha256:     {artifact_evidence.get('artifact_sha256')}")
    print(f"  Numinix Version:   {versions}")
    print(f"  zen-cart.com:      {evidence.get('zencart_com_labels')}")
    print(f"  manifest labels:   {evidence.get('manifest_labels')}")
    for note in release_point_notes:
        print(f"  release point:     {note}")

    arguments = {
        "products_id": args.products_id,
        "tag": tag,
        "description": description,
        "versions": versions,
    }

    print("== Publish to Numinix.com ==")
    print(f"  endpoint:    {args.endpoint}")
    print(f"  products_id: {args.products_id}")
    print(f"  tag:         {tag}")
    print("  description:")
    print(description)

    if args.dry_run:
        print(json.dumps(arguments, indent=2))
        return 0

    bearer = _load_bearer()
    _set_plugin_versions(args.endpoint, bearer, args.products_id, versions)
    print(f"Numinix Version attributes set exactly to: {versions}")
    result = _mcp_call(args.endpoint, bearer, "release_plugin", arguments)
    if result.get("error"):
        print(json.dumps(result, indent=2), file=sys.stderr)
        return 1
    inner = result.get("result") or {}
    if inner.get("isError"):
        print(json.dumps(inner, indent=2), file=sys.stderr)
        return 1
    structured = inner.get("structuredContent") or {}
    print(json.dumps(structured, indent=2))
    print(
        f"\nLive: https://www.numinix.com/index.php?main_page=download_product_info&products_id={args.products_id}"
    )

    print("Skipping the legacy zen-cart.com drain (--skip-zencart-com).")
    print("Next exact-artifact steps:")
    print(f"  1. sync_exact_release_artifact.py --artifact {artifact} --remote-filename <exact-download_filename>.zip")
    print("     (add --allow-noncanonical-remote-name only after verifying the product's deliberate legacy filename)")
    print(f"  2. submit_exact_marketplace_release.py --products-id {args.products_id} --version {tag} --artifact {artifact} ...")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
