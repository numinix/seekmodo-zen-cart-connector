#!/usr/bin/env python3
"""Vendor the canonical `<seekmodo-suggest>` IIFE bundle into a plugin tree.

The Zen Cart connector does not maintain a forked/minified suggest bundle. It
copies the byte-for-byte `suggest.global.js` and `suggest.global.js.map`
artifacts built from `@seekmodo/web-components` in the numinix/seekmodo
monorepo, then writes a small provenance manifest beside them. This keeps the
Plugins Library artifact auditable: the map includes the TypeScript sources
and the provenance file identifies the upstream revision.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_BUNDLE_NAME = "seekmodo_suggest.bundle.js"
SOURCE_MAP_NAME = "suggest.global.js.map"
PROVENANCE_NAME = "seekmodo_suggest.bundle.provenance.json"
HOSTED_LOGO = "https://seekmodo.com/email-assets/seekmodo-lockup.png"


def sha256(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 16), b""):
            h.update(chunk)
    return h.hexdigest()


def find_monorepo_root() -> Path | None:
    env = os.environ.get("SEEKMODO_MONOREPO_ROOT", "").strip()
    candidates: list[Path] = []
    if env:
        candidates.append(Path(env))
    for base in [REPO_ROOT.parent, *REPO_ROOT.parents]:
        candidate = base / "seekmodo"
        if candidate not in candidates:
            candidates.append(candidate)
    for candidate in candidates:
        if (candidate / "packages" / "web-components" / "package.json").is_file():
            return candidate
    return None


def git_revision(repo: Path) -> str:
    result = subprocess.run(
        ["git", "-C", str(repo), "rev-parse", "HEAD"],
        check=True,
        capture_output=True,
        text=True,
    )
    return result.stdout.strip()


def git_tree_clean(repo: Path) -> bool:
    result = subprocess.run(
        [
            "git",
            "-C",
            str(repo),
            "status",
            "--short",
            "--",
            "packages/web-components",
            "packages/sdk",
            "package-lock.json",
        ],
        check=True,
        capture_output=True,
        text=True,
    )
    return result.stdout.strip() == ""


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument(
        "--seekmodo-root",
        default=None,
        help="Path to the numinix/seekmodo checkout used for the build. "
             "Defaults to SEEKMODO_MONOREPO_ROOT or a nearby sibling checkout.",
    )
    ap.add_argument(
        "--version-dir",
        required=True,
        help="Versioned connector tree, e.g. zc_plugins/Seekmodo/v1.3.115.",
    )
    ap.add_argument(
        "--source-revision",
        default=None,
        help="Upstream git revision to record. Defaults to the checkout's HEAD; "
             "pass the squash-merge commit when vendoring artifacts built just before merge.",
    )
    ap.add_argument(
        "--allow-dirty",
        action="store_true",
        help="Allow uncommitted web-components/SDK changes in the source checkout.",
    )
    args = ap.parse_args()

    source_root = Path(args.seekmodo_root) if args.seekmodo_root else find_monorepo_root()
    if source_root is None or not source_root.is_dir():
        print("ERROR: could not locate numinix/seekmodo; pass --seekmodo-root", file=sys.stderr)
        return 2
    source_root = source_root.resolve()

    package_json = source_root / "packages" / "web-components" / "package.json"
    bundle = source_root / "packages" / "web-components" / "dist" / "suggest.global.js"
    source_map = source_root / "packages" / "web-components" / "dist" / SOURCE_MAP_NAME
    for path in (package_json, bundle, source_map):
        if not path.is_file():
            print(f"ERROR: missing {path}; build @seekmodo/web-components first", file=sys.stderr)
            return 2

    if not args.allow_dirty and not git_tree_clean(source_root):
        print(
            "ERROR: source checkout has uncommitted web-components/SDK changes; "
            "commit them or pass --allow-dirty",
            file=sys.stderr,
        )
        return 2

    try:
        package = json.loads(package_json.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        print(f"ERROR: invalid {package_json}: {exc}", file=sys.stderr)
        return 2

    bundle_bytes = bundle.read_bytes()
    bundle_text = bundle_bytes.decode("utf-8", errors="replace")
    if HOSTED_LOGO in bundle_text:
        print("ERROR: bundle still defaults to the hosted Seekmodo logo", file=sys.stderr)
        return 2
    if "data:image/svg+xml" not in bundle_text:
        print("ERROR: bundle is missing the inline SVG brand fallback", file=sys.stderr)
        return 2
    if "sourceMappingURL=suggest.global.js.map" not in bundle_text:
        print("ERROR: bundle does not reference suggest.global.js.map", file=sys.stderr)
        return 2

    try:
        map_json = json.loads(source_map.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        print(f"ERROR: invalid source map JSON: {exc}", file=sys.stderr)
        return 2
    sources = map_json.get("sources") or []
    contents = map_json.get("sourcesContent") or []
    if not sources or len(sources) != len(contents):
        print("ERROR: source map does not include complete sourcesContent", file=sys.stderr)
        return 2
    if not any(str(src).endswith("src/components/suggest.ts") for src in sources):
        print("ERROR: source map does not include src/components/suggest.ts", file=sys.stderr)
        return 2

    version_dir = (REPO_ROOT / args.version_dir).resolve()
    if not version_dir.is_dir():
        print(f"ERROR: version dir missing: {version_dir}", file=sys.stderr)
        return 2
    target_dir = version_dir / "catalog" / "includes" / "templates" / "template_default" / "jscript"
    target_dir.mkdir(parents=True, exist_ok=True)

    target_bundle = target_dir / DEFAULT_BUNDLE_NAME
    target_map = target_dir / SOURCE_MAP_NAME
    shutil.copyfile(bundle, target_bundle)
    shutil.copyfile(source_map, target_map)

    revision = args.source_revision or git_revision(source_root)
    provenance = {
        "package": package.get("name", "@seekmodo/web-components"),
        "package_version": package.get("version"),
        "upstream_repository": "https://github.com/numinix/seekmodo",
        "upstream_revision": revision,
        "upstream_paths": [
            "packages/web-components/dist/suggest.global.js",
            "packages/web-components/dist/suggest.global.js.map",
        ],
        "bundle_file": DEFAULT_BUNDLE_NAME,
        "source_map_file": SOURCE_MAP_NAME,
        "copy_mode": "byte-for-byte",
        "bundle_sha256": sha256(target_bundle),
        "bundle_bytes": target_bundle.stat().st_size,
        "source_map_sha256": sha256(target_map),
        "source_map_bytes": target_map.stat().st_size,
        "notes": (
            "The minified bundle is the canonical @seekmodo/web-components "
            "suggest.global.js artifact renamed for the Zen Cart connector. "
            "The source map is shipped beside it and includes complete TypeScript "
            "sourcesContent. The default brand mark is an inline SVG data URI, "
            "not a hosted image."
        ),
    }
    (target_dir / PROVENANCE_NAME).write_text(
        json.dumps(provenance, indent=2) + "\n",
        encoding="utf-8",
        newline="\n",
    )

    print(f"vendored {target_bundle.relative_to(REPO_ROOT)}")
    print(f"vendored {target_map.relative_to(REPO_ROOT)}")
    print(f"wrote {(target_dir / PROVENANCE_NAME).relative_to(REPO_ROOT)}")
    print(f"upstream: {package.get('version')} @ {revision}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
