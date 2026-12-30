#!/usr/bin/env python3
"""Verify the merchant-facing Zen Cart bundle against matrix component artifacts.

The zctest matrix intentionally builds one component artifact per plugin in
this repository. Merchants download one bundle containing both plugins. This
tool proves that every file below each bundled ``zc_plugins/<Key>/<version>``
root is byte-for-byte identical to the matrix-tested component artifact, then
writes a ``<bundle>.evidence.json`` sidecar whose primary identity can be used
by the exact Numinix/zen-cart.com release tooling.

The strict default also requires the local checkout to be clean and exactly at
the evidenced commit. ``--skip-repo-check`` exists only for diagnostics and is
recorded in the sidecar; never use it for release evidence.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import subprocess
import sys
import zipfile
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

REPO_ROOT = Path(__file__).resolve().parent.parent
SHA256_RE = re.compile(r"^[0-9a-f]{64}$")
COMMIT_RE = re.compile(r"^[0-9a-f]{40}$")
ALLOWED_TOP_LEVEL = {"assets", "license.txt", "README.html", "zc_plugins"}
FORBIDDEN_PREFIXES = (".git/", ".github/", "tools/", "zctest/")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def load_json_file(path: Path, label: str) -> dict[str, Any]:
    if not path.is_file():
        raise ValueError(f"{label} not found: {path}")
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except Exception as exc:
        raise ValueError(f"{label} is not valid JSON: {path}: {exc}") from exc
    if not isinstance(data, dict):
        raise ValueError(f"{label} must contain a JSON object: {path}")
    return data


def parse_component(value: str) -> tuple[str, Path]:
    key, separator, raw_path = value.partition("=")
    key = key.strip()
    if not separator or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_-]{0,80}", key):
        raise ValueError(f"--component must use PluginKey=C:/path/to/artifact.zip: {value}")
    path = Path(raw_path).expanduser()
    if not path.is_file():
        raise ValueError(f"component artifact not found for {key}: {path}")
    return key, path


def component_sidecar(path: Path) -> dict[str, Any]:
    return load_json_file(path.with_name(path.name + ".evidence.json"), "component evidence sidecar")


def zip_entries(path: Path) -> dict[str, bytes]:
    try:
        with zipfile.ZipFile(path, "r") as zf:
            entries: dict[str, bytes] = {}
            duplicates: list[str] = []
            for info in zf.infolist():
                if info.is_dir():
                    continue
                if info.filename in entries:
                    duplicates.append(info.filename)
                    continue
                entries[info.filename] = zf.read(info.filename)
            if duplicates:
                raise ValueError(f"duplicate zip entries in {path}: {', '.join(sorted(duplicates)[:8])}")
            return entries
    except zipfile.BadZipFile as exc:
        raise ValueError(f"not a valid zip: {path}") from exc


def plugin_tree(entries: dict[str, bytes], key: str, version: str) -> dict[str, bytes]:
    prefix = f"zc_plugins/{key}/{version}/"
    return {
        name[len(prefix):]: data
        for name, data in entries.items()
        if name.startswith(prefix)
    }


def git_output(repo: Path, args: list[str]) -> str:
    proc = subprocess.run(
        ["git", *args],
        cwd=repo,
        text=True,
        capture_output=True,
        check=False,
    )
    if proc.returncode != 0:
        detail = (proc.stderr or proc.stdout).strip()[-1000:]
        raise ValueError(f"git {' '.join(args)} failed in {repo}: {detail}")
    return proc.stdout.strip()


def validate_repo_checkout(repo: Path, commit: str) -> dict[str, Any]:
    head = git_output(repo, ["rev-parse", "HEAD"])
    status = git_output(repo, ["status", "--porcelain"])
    if head != commit:
        raise ValueError(f"repository HEAD {head} does not match evidenced commit {commit}")
    if status:
        raise ValueError("repository checkout is not clean; build evidence from the exact clean commit")
    return {
        "repo_path": str(repo),
        "head_sha": head,
        "clean": True,
    }


def load_bundle_declaration(repo: Path) -> tuple[str, list[str]]:
    data = load_json_file(repo / "release-package.json", "release package declaration")
    bundle = data.get("zenCartBundle") if data.get("schema") == 1 else None
    if not isinstance(bundle, dict):
        raise ValueError("release-package.json must be schema 1 and contain zenCartBundle")
    primary = str(bundle.get("primaryPlugin") or "")
    plugins = bundle.get("plugins")
    if not primary or not isinstance(plugins, list) or not all(isinstance(item, str) for item in plugins):
        raise ValueError("release-package.json zenCartBundle lacks primaryPlugin/plugins")
    if primary not in plugins:
        raise ValueError("release-package.json primaryPlugin must appear in plugins")
    return primary, list(plugins)


def validate_component(
    key: str,
    artifact: Path,
) -> tuple[dict[str, Any], dict[str, bytes]]:
    sidecar = component_sidecar(artifact)
    plugin_key = str(sidecar.get("plugin_key") or "")
    plugin_version = str(sidecar.get("plugin_version") or "")
    commit = str(sidecar.get("plugin_commit_sha") or "")
    expected_sha = str(sidecar.get("artifact_sha256") or "").lower()
    actual_sha = sha256_file(artifact)
    if plugin_key != key:
        raise ValueError(f"{artifact} evidence key is {plugin_key or 'missing'}, expected {key}")
    if not re.fullmatch(r"v\d+\.\d+\.\d+", plugin_version):
        raise ValueError(f"{artifact} evidence has invalid plugin_version {plugin_version!r}")
    if not COMMIT_RE.fullmatch(commit):
        raise ValueError(f"{artifact} evidence lacks a full plugin commit SHA")
    if not SHA256_RE.fullmatch(expected_sha):
        raise ValueError(f"{artifact} evidence lacks a valid artifact_sha256")
    if actual_sha != expected_sha:
        raise ValueError(f"{artifact} hash mismatch: local={actual_sha} evidence={expected_sha}")
    if sidecar.get("dirty") is not False or sidecar.get("release_eligible") is not True:
        raise ValueError(f"{artifact} evidence is not a clean release-eligible component artifact")
    if sidecar.get("validation_errors"):
        raise ValueError(f"{artifact} evidence carries validation errors: {sidecar.get('validation_errors')}")

    entries = zip_entries(artifact)
    tree = plugin_tree(entries, key, plugin_version)
    if not tree:
        raise ValueError(f"{artifact} contains no zc_plugins/{key}/{plugin_version}/ files")
    component = {
        "artifact_path": str(artifact),
        "artifact_sha256": actual_sha,
        "plugin_key": key,
        "plugin_version": plugin_version,
        "plugin_commit_sha": commit,
        "plugin_repo_url": str(sidecar.get("plugin_repo_url") or ""),
        "contract_file": str(sidecar.get("contract_file") or ""),
        "contract_sha256": str(sidecar.get("contract_sha256") or ""),
        "compatibility": sidecar.get("compatibility") if isinstance(sidecar.get("compatibility"), dict) else {},
        "matrix_component_file_count": len(tree),
    }
    return component, tree


def compare_bundle(
    bundle: Path,
    components: dict[str, tuple[dict[str, Any], dict[str, bytes]]],
    *,
    primary: str,
    declared_plugins: list[str],
) -> dict[str, Any]:
    bundle_entries = zip_entries(bundle)
    names = sorted(bundle_entries)
    errors: list[str] = []

    unexpected_top = sorted({name.split("/", 1)[0] for name in names} - ALLOWED_TOP_LEVEL)
    if unexpected_top:
        errors.append("unexpected top-level bundle entries: " + ", ".join(unexpected_top))
    forbidden = [
        name for name in names
        if name == "release-package.json" or any(name.startswith(prefix) for prefix in FORBIDDEN_PREFIXES)
    ]
    if forbidden:
        errors.append("forbidden repository entries in merchant bundle: " + ", ".join(forbidden[:10]))
    for required in ["README.html", "license.txt"]:
        if required not in bundle_entries:
            errors.append(f"missing rendered documentation entry {required}")

    root_keys = sorted({
        name.split("/")[1]
        for name in names
        if name.startswith("zc_plugins/") and len(name.split("/")) > 2
    })
    if root_keys != sorted(declared_plugins):
        errors.append(f"bundle plugin roots {root_keys} do not match declaration {sorted(declared_plugins)}")

    compared_files = 0
    compared_bytes = 0
    component_results: dict[str, Any] = {}
    for key in declared_plugins:
        component, component_tree = components[key]
        version = str(component["plugin_version"])
        versioned_roots = sorted({
            name.split("/")[2]
            for name in names
            if name.startswith(f"zc_plugins/{key}/") and len(name.split("/")) > 2
        })
        if versioned_roots != [version]:
            errors.append(f"bundle versions for {key} are {versioned_roots}, expected exactly [{version}]")
        bundle_tree = plugin_tree(bundle_entries, key, version)
        missing = sorted(set(component_tree) - set(bundle_tree))
        extra = sorted(set(bundle_tree) - set(component_tree))
        different = sorted(
            rel for rel in set(component_tree) & set(bundle_tree)
            if component_tree[rel] != bundle_tree[rel]
        )
        line_ending_only = sorted(
            rel for rel in different
            if component_tree[rel].replace(b"\r\n", b"\n") == bundle_tree[rel].replace(b"\r\n", b"\n")
        )
        for label, values in [("missing", missing), ("extra", extra), ("different", different)]:
            if values:
                preview = ", ".join(values[:8])
                errors.append(f"{key} bundle tree has {len(values)} {label} file(s): {preview}")
        if line_ending_only:
            errors.append(
                f"{key} differs only by CRLF/LF line endings in {len(line_ending_only)} file(s); "
                "build the release from a checkout made with git -c core.autocrlf=false"
            )
        compared_files += len(component_tree)
        compared_bytes += sum(len(data) for data in component_tree.values())
        result = dict(component)
        result.update({
            "bundle_file_count": len(bundle_tree),
            "missing_files": len(missing),
            "extra_files": len(extra),
            "different_files": len(different),
        })
        component_results[key] = result

    if errors:
        raise ValueError("merchant bundle comparison failed: " + "; ".join(errors))

    return {
        "bundle_entries": len(names),
        "compared_files": compared_files,
        "compared_bytes": compared_bytes,
        "documentation_entries": sorted(name for name in names if not name.startswith("zc_plugins/")),
        "components": component_results,
    }


def build_evidence(
    *,
    bundle: Path,
    primary: str,
    declared_plugins: list[str],
    comparison: dict[str, Any],
    repo_check: dict[str, Any] | None,
    repo_check_skipped: bool,
) -> dict[str, Any]:
    components = comparison["components"]
    primary_component = components[primary]
    commit = str(primary_component["plugin_commit_sha"])
    bundle_sha = sha256_file(bundle)
    evidence: dict[str, Any] = {
        "artifact_type": "merchant_bundle",
        "artifact_path": str(bundle),
        "artifact_sha256": bundle_sha,
        "built_from_ref": "HEAD",
        "compatibility": primary_component.get("compatibility") or {},
        "contract_file": primary_component.get("contract_file") or "",
        "contract_sha256": primary_component.get("contract_sha256") or "",
        "created_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "dirty": False,
        "file_count": comparison["bundle_entries"],
        "install_mode": "encapsulated",
        "plugin_commit_sha": commit,
        "plugin_key": primary,
        "plugin_repo_url": primary_component.get("plugin_repo_url") or "",
        "plugin_version": primary_component.get("plugin_version") or "",
        "release_eligible": True,
        "validation_errors": [],
        "validation_warnings": [],
        "bundle_declaration": {
            "schema": 1,
            "primary_plugin": primary,
            "plugins": declared_plugins,
        },
        "bundle_components": components,
        "bundle_comparison": {
            "compared_files": comparison["compared_files"],
            "compared_bytes": comparison["compared_bytes"],
            "documentation_entries": comparison["documentation_entries"],
            "plugin_file_integrity": "byte-for-byte match with matrix component artifacts",
        },
        "repo_check_skipped": repo_check_skipped,
    }
    if repo_check is not None:
        evidence["repo_check"] = repo_check
    return evidence


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--bundle", required=True, help="merchant-facing bundle zip")
    parser.add_argument(
        "--component",
        action="append",
        required=True,
        help="PluginKey=C:/path/to/matrix-component.zip; repeat for every declared plugin",
    )
    parser.add_argument("--output", default=None, help="evidence sidecar path (default: <bundle>.evidence.json)")
    parser.add_argument("--repo", default=str(REPO_ROOT), help="clean connector checkout used for the bundle")
    parser.add_argument("--skip-repo-check", action="store_true", help="diagnostic only; omit clean-checkout enforcement")
    args = parser.parse_args(argv)

    try:
        bundle = Path(args.bundle).expanduser().resolve()
        if not bundle.is_file():
            raise ValueError(f"merchant bundle not found: {bundle}")
        repo = Path(args.repo).expanduser().resolve()
        primary, declared_plugins = load_bundle_declaration(repo)
        parsed_pairs = [parse_component(value) for value in args.component]
        parsed_keys = [key for key, _path in parsed_pairs]
        if len(parsed_keys) != len(set(parsed_keys)):
            raise ValueError(f"duplicate --component plugin keys: {sorted(parsed_keys)}")
        parsed = dict(parsed_pairs)
        if sorted(parsed) != sorted(declared_plugins):
            raise ValueError(
                "--component keys must exactly match release-package.json plugins: "
                f"given={sorted(parsed)} declared={sorted(declared_plugins)}"
            )
        components = {
            key: validate_component(key, path)
            for key, path in parsed.items()
        }
        commits = {components[key][0]["plugin_commit_sha"] for key in declared_plugins}
        if len(commits) != 1:
            raise ValueError(f"component artifacts do not share one plugin commit: {sorted(commits)}")
        commit = next(iter(commits))
        repo_check = None if args.skip_repo_check else validate_repo_checkout(repo, commit)
        comparison = compare_bundle(bundle, components, primary=primary, declared_plugins=declared_plugins)
        evidence = build_evidence(
            bundle=bundle,
            primary=primary,
            declared_plugins=declared_plugins,
            comparison=comparison,
            repo_check=repo_check,
            repo_check_skipped=bool(args.skip_repo_check),
        )
        output = Path(args.output).expanduser() if args.output else bundle.with_name(bundle.name + ".evidence.json")
        output.write_text(json.dumps(evidence, indent=2, sort_keys=True) + "\n", encoding="utf-8", newline="\n")
    except (ValueError, OSError) as exc:
        print(f"release bundle verification failed closed: {exc}", file=sys.stderr)
        return 2

    print(json.dumps({
        "artifact": str(bundle),
        "artifact_sha256": evidence["artifact_sha256"],
        "compared_files": comparison["compared_files"],
        "components": sorted(declared_plugins),
        "evidence": str(output),
        "plugin_commit_sha": evidence["plugin_commit_sha"],
        "status": "passed",
    }, indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
