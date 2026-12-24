"""Build a Zen Cart connector release zip from the plugin tree.

Repo: github.com/numinix/seekmodo-zen-cart-connector

Produces a Zen Cart-compatible plugin zip plus a SHA-256 sidecar, an
ed25519 detached signature for release-provenance verification, and
(optionally) a ``manifest.json`` entry suitable for publishing to the
seekmodo monorepo's ``services/marketing-site/public/plugins/``
directory. The Plugins Library connector has no in-plugin updater; the
signature is distribution metadata only and no signing trust root is
vendored into the plugin tree.

================================================================
ROUTINE RELEASES ARE OPERATOR-LOCAL.
================================================================

Per the seekmodo monorepo's ``.cursor/rules/deploy.mdc`` + AGENTS.md
§1, GitHub Actions is not used for routine deploys (it costs us
billable minutes). The routine release path is operator-local:

    git tag v<X.Y.Z>
    git push origin v<X.Y.Z>
    python tools/build_release.py --auto-pr

``--auto-pr`` opens a PR against ``numinix/seekmodo`` carrying the
new manifest entry + zip under
``services/marketing-site/public/plugins/``. When that PR merges to
``main``, the seek-api01 deploy webhook sees the
``services/marketing-site/**`` change and redeploys marketing-site,
publishing the new download at
``https://seekmodo.com/plugins/seekmodo-zen-cart-v<X.Y.Z>.zip``
within ~2 minutes. The *deployment* is webhook-driven; only the
artefact build is operator-local. **No GHA minutes are consumed.**

The legacy ``.github/workflows/release.yml`` is retained as a
``workflow_dispatch``-only emergency fallback for the case where an
operator can't run ``tools/build_release.py`` from their workstation
(e.g. ed25519 signing key unavailable locally) and needs GHA to
build + sign + open the PR. It is not the routine path.

The version is read from the highest-numbered ``v*/manifest.php``'s
``pluginVersion`` field.

Run from the connector repo root:

    python tools/build_release.py
    python tools/build_release.py --bump patch
    python tools/build_release.py --manifest-path manifest.json
    python tools/build_release.py --auto-pr   # opens a PR into seekmodo

ED25519 signing (Sprint 4 PR 1):

The signing key is a PEM-encoded ed25519 private key on the build
host.  In CI it lives at ``seek-api01:/etc/numinix/release-signing.key``
(also accepted at the legacy ``/etc/numinix/marketing-jwt.ed25519``
path so we can re-use the existing M5 keypair).  Locally you can
override the path with ``RELEASE_SIGNING_KEY_PATH=/path/to/key``;
when no key is found the script signs with an in-memory ephemeral
keypair and embeds a warning ``signed_with: dev-ephemeral`` flag in
the manifest.json so we never silently ship an unverifiable build
to production.

The corresponding ed25519 public key is published as a JWK in
``https://seekmodo.com/.well-known/jwks.json`` (the marketing site's
existing JWKS surface — same key that signs pairing JWTs). It is used
by operators and release automation to verify the downloadable zip.
It is deliberately **not** copied into ``zc_plugins``: shipping a
release trust root inside the plugin was part of the removed in-plugin
self-updater design.

The signature itself is computed over the raw bytes of the connector
release zip (the same bytes whose SHA-256 lives in
``manifest.json#sha256``).  It's emitted as a detached
``<zip>.sig`` sidecar AND as a ``sig`` field in the manifest entry,
both base64-url-encoded.
"""
from __future__ import annotations

import argparse
import base64
import datetime as dt
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path
from typing import Any

try:
    # cryptography ships with most CI runners; we only need the
    # tiny ed25519 surface from it. Falls back to PyNaCl below if
    # this import fails (some Alpine-based CI runners ship PyNaCl
    # but not cryptography).
    from cryptography.hazmat.primitives import serialization as _crypto_serialization
    from cryptography.hazmat.primitives.asymmetric.ed25519 import (
        Ed25519PrivateKey,
        Ed25519PublicKey,
    )
    _CRYPTO_BACKEND = "cryptography"
except Exception:  # pragma: no cover — exercised on slim CI runners
    _crypto_serialization = None
    Ed25519PrivateKey = None  # type: ignore[assignment]
    Ed25519PublicKey = None  # type: ignore[assignment]
    _CRYPTO_BACKEND = None
    try:
        from nacl.signing import SigningKey as _NaclSigningKey  # type: ignore[import-not-found]
        _CRYPTO_BACKEND = "pynacl"
    except Exception:
        _NaclSigningKey = None  # type: ignore[assignment]

REPO_ROOT = Path(__file__).resolve().parent.parent
ZC_PLUGINS_ROOT = REPO_ROOT / "zc_plugins"
PLUGIN_ROOT = ZC_PLUGINS_ROOT / "Seekmodo"
CHATBOT_PLUGIN_ROOT = ZC_PLUGINS_ROOT / "SeekmodoAiChatbot"
RELEASE_PACKAGE_JSON = REPO_ROOT / "release-package.json"
MANIFEST_RE = re.compile(r"'pluginVersion'\s*=>\s*'v(\d+)\.(\d+)\.(\d+)'")
DIST_DIR = REPO_ROOT / "dist"
CONNECTOR_DOCS_YAML = REPO_ROOT / "connector-docs" / "zen-cart.yaml"
LICENSE_TXT = REPO_ROOT / "license.txt"


def _find_seekmodo_monorepo_root() -> Path:
    """Locate the sibling numinix/seekmodo checkout without assuming a depth.

    Operators keep this connector in several layouts (repo root, connectors/
    subdirectory, or a git worktree). SEEKMODO_MONOREPO_ROOT still wins when set.
    """
    env = os.environ.get("SEEKMODO_MONOREPO_ROOT", "").strip()
    candidates: list[Path] = []
    if env:
        candidates.append(Path(env))
    for base in [REPO_ROOT.parent, *REPO_ROOT.parents]:
        candidate = base / "seekmodo"
        if candidate not in candidates:
            candidates.append(candidate)
    for candidate in candidates:
        if (candidate / "tools" / "render_connector_docs.mjs").is_file():
            return candidate
    # Return the first candidate so the downstream missing-file error names a
    # useful path instead of failing obscurely.
    return candidates[0] if candidates else REPO_ROOT.parent / "seekmodo"


SEEKMODO_MONOREPO_ROOT = _find_seekmodo_monorepo_root()
RENDER_DOCS_SCRIPT = SEEKMODO_MONOREPO_ROOT / "tools" / "render_connector_docs.mjs"

# Where the ed25519 release-signing private key lives in production.
# In dev/local we accept a RELEASE_SIGNING_KEY_PATH env override;
# without one we walk a priority list of well-known paths, preferring
# the kid-namespaced path so future rotations can stage a new key on
# disk before flipping `_RELEASE_SIGNING_KID`, with no clobbering of
# the prior key. Only after exhausting every path do we fall back to
# an ephemeral in-memory keypair. Production release publication must
# not use that fallback; the resulting manifest is explicitly marked
# ``signed_with: dev-ephemeral`` so it cannot be mistaken for a
# production-signed artifact.
_RELEASE_SIGNING_KID = "seekmodo-2026-06-r2"
_RELEASE_SIGNING_KEY_DEFAULT = "/etc/numinix/release-signing.key"
_RELEASE_SIGNING_KEY_LEGACY = "/etc/numinix/marketing-jwt.ed25519"

# Canonical public key for `_RELEASE_SIGNING_KID` (JWK ``x``,
# base64url-nopad). Build hosts that resolve *any* key file under the
# kid-namespaced path used to stamp this kid onto whatever seed was
# present — v1.3.27..v1.3.30 shipped with a wrong ``x`` labeled as
# ``seekmodo-2026-06-r2``, which made published signatures fail
# verification. Pin the expected material so a mis-named private key
# fails the build.
_RELEASE_SIGNING_PUB_X = "ozNs5QQUhP6YNjE_KffhJqYtDQL8m2mHzWNivlhgoPA"

# Note the LEGACY pre-rotation kid we still recognize in old manifests
# / vendored pubkeys. Surfaced here for the operator-facing key-
# inventory section of docs/SIGNING_KEYS.md, not consumed by this
# script.  Earlier builds incorrectly labeled the seekmodo
# release-signing key as `marketing-2026-05`; that label is dead.
_LEGACY_RELEASE_SIGNING_KID = "marketing-2026-05"

# Public download base. Every release zip lives at
# ``<DOWNLOAD_BASE>/<basename>``; the manifest references this URL so
# merchants and release automation can find the current package. The
# plugin itself does not poll this manifest.
DOWNLOAD_BASE = "https://seekmodo.com/plugins"

# Which gateway version this connector requires at minimum for its
# explicit paired service API calls. Bumped when the connector depends
# on a gateway response field or endpoint introduced at >= some version.
MIN_COMPATIBLE_GATEWAY = "0.1.0"

# Which target seekmodo monorepo + branch the auto-PR lands in.
SEEKMODO_REPO = "numinix/seekmodo"
SEEKMODO_DEFAULT_BRANCH = "main"
SEEKMODO_MANIFEST_REL = "services/marketing-site/public/plugins/manifest.json"
SEEKMODO_PLUGINS_DIR_REL = "services/marketing-site/public/plugins"
SEEKMODO_VERSION_HISTORY_PAGE_REL = (
    "services/marketing-site/app/(marketing)/plugins/zen-cart/page.tsx"
)
SYNC_VERSION_HISTORY_SCRIPT = SEEKMODO_MONOREPO_ROOT / "tools" / "sync_connector_version_history.py"


def _run(cmd: list[str], cwd: Path | None = None, check: bool = True, env: dict | None = None) -> subprocess.CompletedProcess:
    """Thin subprocess.run wrapper that prints the command first."""
    print("  $ " + " ".join(cmd))
    result = subprocess.run(
        cmd,
        cwd=str(cwd) if cwd else None,
        check=False,
        env={**os.environ, **(env or {})},
        capture_output=True,
        text=True,
    )
    if result.stdout:
        print(result.stdout.rstrip())
    if result.stderr:
        print(result.stderr.rstrip(), file=sys.stderr)
    if check and result.returncode != 0:
        raise subprocess.CalledProcessError(result.returncode, cmd, result.stdout, result.stderr)
    return result


def discover_current_version() -> tuple[Path, tuple[int, int, int]]:
    """Find the highest-numbered v*/manifest.php under the plugin root."""
    versions: list[tuple[tuple[int, int, int], Path]] = []
    for entry in PLUGIN_ROOT.iterdir():
        if not entry.is_dir():
            continue
        m = re.fullmatch(r"v(\d+)\.(\d+)\.(\d+)", entry.name)
        if m is None:
            continue
        manifest = entry / "manifest.php"
        if not manifest.is_file():
            continue
        versions.append(((int(m.group(1)), int(m.group(2)), int(m.group(3))), entry))
    if not versions:
        print(f"ERROR: no v*.*.* directories under {PLUGIN_ROOT}", file=sys.stderr)
        sys.exit(2)
    versions.sort()
    triple, path = versions[-1]
    return path, triple


def bump(triple: tuple[int, int, int], part: str) -> tuple[int, int, int]:
    major, minor, patch = triple
    if part == "major":
        return (major + 1, 0, 0)
    if part == "minor":
        return (major, minor + 1, 0)
    if part == "patch":
        return (major, minor, patch + 1)
    raise ValueError(f"unknown bump part: {part}")


def write_manifest_version(manifest: Path, triple: tuple[int, int, int]) -> None:
    raw = manifest.read_text(encoding="utf-8")
    new_str = f"v{triple[0]}.{triple[1]}.{triple[2]}"
    if not MANIFEST_RE.search(raw):
        raise SystemExit(f"ERROR: pluginVersion not found in {manifest}")
    raw = MANIFEST_RE.sub(f"'pluginVersion' => '{new_str}'", raw)
    manifest.write_text(raw, encoding="utf-8", newline="\n")
    print(f"  manifest.php updated -> pluginVersion={new_str}")


# ---------------------------------------------------------------------------
# Vendored SDK subset — deterministic and PHP 7.4-compatible.
#
# The shared numinix/seekmodo-connector SDK as a whole requires PHP 8 and
# pulls PSR interfaces Zen Cart stores do not need. The Plugins Library
# connector therefore ships only the small GPL-compatible subset it actually
# uses. Those files are committed under the versioned plugin tree so the zip
# contents are reviewable and reproducible without a Composer network fetch.
# This function validates that subset and can repair it from a sibling SDK
# checkout; it deliberately never vendors the full PHP 8-only SDK.
# ---------------------------------------------------------------------------

SDK_PACKAGE = "numinix/seekmodo-connector"
SDK_DEST_REL = Path("catalog") / "includes" / "library" / "Numinix" / "SeekmodoSdk"
SDK_RUNTIME_FILES = [
    Path("Search") / "MeasurementNormalizer.php",
]


def vendor_sdk(version_dir: Path) -> int:
    """Ensure the PHP 7.4-compatible SDK subset is present in the plugin tree."""
    print(f"-- validating vendored {SDK_PACKAGE} subset in {SDK_DEST_REL.as_posix()}")
    dest = version_dir / SDK_DEST_REL
    missing = [rel for rel in SDK_RUNTIME_FILES if not (dest / rel).is_file()]
    if not missing:
        count = sum(1 for _ in dest.rglob("*.php"))
        print(f"  SDK subset present in plugin tree ({count} PHP file(s)); no network fetch needed.")
        return count

    sdk_root = os.environ.get("SEEKMODO_PHP_SDK_ROOT", "").strip()
    candidates = []
    if sdk_root:
        candidates.append(Path(sdk_root) / "src")
    for base in [REPO_ROOT.parent, *REPO_ROOT.parents]:
        candidate = base / "seekmodo-php-sdk" / "src"
        if candidate not in candidates:
            candidates.append(candidate)

    sdk_src = next((path for path in candidates if path.is_dir()), None)
    if sdk_src is None:
        raise SystemExit(
            "ERROR: required vendored SDK file(s) missing: "
            + ", ".join(rel.as_posix() for rel in missing)
            + ". Commit the SDK subset into the plugin tree or set SEEKMODO_PHP_SDK_ROOT."
        )

    copied = 0
    for rel in missing:
        src = sdk_src / rel
        if not src.is_file():
            raise SystemExit(f"ERROR: required SDK file missing from {sdk_src}: {rel.as_posix()}")
        out = dest / rel
        out.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(src, out)
        copied += 1
        print(f"  restored {rel.as_posix()} from {sdk_src}")

    count = sum(1 for _ in dest.rglob("*.php")) if dest.is_dir() else 0
    print(f"  vendored SDK subset complete ({count} PHP file(s); restored {copied})")
    return count


def _add_plugin_tree_to_zip(
    zf: zipfile.ZipFile,
    version_dir: Path,
    plugin_name: str,
    version_folder: str,
) -> tuple[int, list[str]]:
    """Write one encapsulated plugin tree under zc_plugins/<name>/<version>/."""
    rel_root = Path("zc_plugins") / plugin_name / version_folder
    skipped: list[str] = []
    written = 0
    for path in sorted(version_dir.rglob("*")):
        if path.is_dir():
            continue
        if path.name == ".DS_Store":
            continue
        if any(part.startswith(".") for part in path.relative_to(version_dir).parts):
            skipped.append(str(path.relative_to(version_dir)))
            continue
        arcname = (rel_root / path.relative_to(version_dir)).as_posix()
        zf.write(path, arcname)
        written += 1
    return written, skipped


def discover_chatbot_version() -> tuple[Path, str] | None:
    """Highest SeekmodoAiChatbot version tree, if vendored into this repo."""
    if not CHATBOT_PLUGIN_ROOT.is_dir():
        return None
    best: tuple[tuple[int, int, int], Path] | None = None
    for child in CHATBOT_PLUGIN_ROOT.iterdir():
        if not child.is_dir() or not child.name.startswith("v"):
            continue
        manifest = child / "manifest.php"
        if not manifest.is_file():
            continue
        m = MANIFEST_RE.search(manifest.read_text(encoding="utf-8", errors="replace"))
        if not m:
            continue
        triple = (int(m.group(1)), int(m.group(2)), int(m.group(3)))
        if best is None or triple > best[0]:
            best = (triple, child)
    if best is None:
        return None
    return best[1], best[1].name


def discover_versioned_plugin_keys() -> list[str]:
    """Plugin keys with at least one versioned manifest below zc_plugins/."""
    keys: list[str] = []
    if not ZC_PLUGINS_ROOT.is_dir():
        return keys
    for plugin_dir in sorted(ZC_PLUGINS_ROOT.iterdir(), key=lambda path: path.name):
        if not plugin_dir.is_dir():
            continue
        for version_dir in plugin_dir.iterdir():
            if version_dir.is_dir() and (version_dir / "manifest.php").is_file():
                keys.append(plugin_dir.name)
                break
    return keys


def validate_release_package_manifest() -> list[str]:
    """Fail closed when the repository bundle declaration drifts.

    Numinix.com repackages the raw git archive server-side. The raw archive
    needs one machine-readable declaration so that automation does not have
    to guess whether sibling zc_plugins roots belong in the merchant zip.
    """
    errors: list[str] = []
    data: Any = None
    if not RELEASE_PACKAGE_JSON.is_file():
        errors.append(f"missing {RELEASE_PACKAGE_JSON.relative_to(REPO_ROOT)}")
    else:
        try:
            data = json.loads(RELEASE_PACKAGE_JSON.read_text(encoding="utf-8"))
        except Exception as exc:
            errors.append(f"release-package.json is not valid JSON: {exc}")

    plugins: list[str] = []
    primary = ""
    if not errors:
        if not isinstance(data, dict) or data.get("schema") != 1:
            errors.append("release-package.json schema must be 1")
        bundle = data.get("zenCartBundle") if isinstance(data, dict) else None
        if not isinstance(bundle, dict):
            errors.append("release-package.json lacks zenCartBundle")
            bundle = {}
        primary = str(bundle.get("primaryPlugin") or "")
        raw_plugins = bundle.get("plugins")
        if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_-]{0,80}", primary):
            errors.append("zenCartBundle.primaryPlugin is missing or invalid")
        if not isinstance(raw_plugins, list) or not raw_plugins:
            errors.append("zenCartBundle.plugins must be a non-empty list")
            raw_plugins = []
        for item in raw_plugins:
            if not isinstance(item, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_-]{0,80}", item):
                errors.append("zenCartBundle.plugins contains an invalid plugin key")
                continue
            if item in plugins:
                errors.append(f"duplicate zenCartBundle plugin {item}")
                continue
            plugins.append(item)
        if primary and primary not in plugins:
            errors.append("zenCartBundle.primaryPlugin must also appear in plugins")

    actual = discover_versioned_plugin_keys()
    if not actual:
        errors.append("no versioned plugin roots found below zc_plugins/")
    if plugins and actual and sorted(plugins) != actual:
        errors.append(
            "zenCartBundle.plugins does not match zc_plugins roots: "
            f"declared={sorted(plugins)} actual={actual}"
        )
    if primary != "Seekmodo":
        errors.append("zenCartBundle.primaryPlugin must be Seekmodo for this connector repository")

    if errors:
        raise RuntimeError("release package declaration invalid: " + "; ".join(errors))
    print(f"  validated release-package.json bundle: {', '.join(plugins)}")
    return plugins


def build_zip(version_dir: Path, version: str) -> Path:
    DIST_DIR.mkdir(parents=True, exist_ok=True)
    out = DIST_DIR / f"seekmodo-zen-cart-{version}.zip"
    if out.exists():
        out.unlink()

    # Plugin Manager expects zc_plugins/<PluginName>/<version>/ trees.
    # One download ships Seekmodo (search) plus SeekmodoAiChatbot (chat /
    # tickets) so merchants get a single marketplace product.
    skipped: list[str] = []
    written = 0
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as zf:
        n, s = _add_plugin_tree_to_zip(zf, version_dir, "Seekmodo", version)
        written += n
        skipped.extend(s)

        chatbot = discover_chatbot_version()
        if chatbot is None:
            raise RuntimeError(
                "zc_plugins/SeekmodoAiChatbot missing or unreadable; the release "
                "package contract includes Seekmodo AI Chatbot and must not be "
                "published as a search-only zip"
            )
        else:
            chat_dir, chat_ver = chatbot
            n, s = _add_plugin_tree_to_zip(
                zf, chat_dir, "SeekmodoAiChatbot", chat_ver
            )
            written += n
            skipped.extend(s)
            print(f"  bundled SeekmodoAiChatbot/{chat_ver} ({n} files)")

    rel = out.relative_to(REPO_ROOT)
    print(f"  built {rel} ({written} files, {out.stat().st_size:,} bytes)")
    if skipped:
        print(f"  skipped {len(skipped)} dotfile(s)")
    return out


def render_connector_docs(version: str) -> Path:
    """Render branded README.html + assets/ via the seekmodo monorepo tool."""
    if not CONNECTOR_DOCS_YAML.exists():
        raise FileNotFoundError(
            f"connector docs content missing: {CONNECTOR_DOCS_YAML}"
        )
    if not RENDER_DOCS_SCRIPT.exists():
        raise FileNotFoundError(
            f"render_connector_docs.mjs missing: {RENDER_DOCS_SCRIPT}\n"
            "Set SEEKMODO_MONOREPO_ROOT to the numinix/seekmodo checkout."
        )
    out_dir = Path(tempfile.mkdtemp(prefix="seekmodo-connector-docs-"))
    cmd = [
        "node",
        str(RENDER_DOCS_SCRIPT),
        "--content",
        str(CONNECTOR_DOCS_YAML),
        "--version",
        version,
        "--output",
        str(out_dir),
    ]
    print(f"  render docs: {' '.join(cmd)}")
    # render_connector_docs.mjs shells out to `python` for YAML parsing.
    # Operators often run this build through a portable Python that is not on
    # PATH, so expose that same interpreter to the child Node process.
    env = os.environ.copy()
    env["PATH"] = str(Path(sys.executable).resolve().parent) + os.pathsep + env.get("PATH", "")
    result = subprocess.run(cmd, capture_output=True, text=True, env=env)
    if result.returncode != 0:
        print(result.stdout, end="")
        print(result.stderr, end="", file=sys.stderr)
        raise RuntimeError(f"connector docs render failed (exit {result.returncode})")
    if result.stdout.strip():
        print(f"  {result.stdout.strip()}")
    readme = out_dir / "README.html"
    if not readme.exists():
        raise RuntimeError(f"docs render did not produce README.html in {out_dir}")
    strip_external_font_links(readme)
    normalize_packaged_readme_license(readme)
    substitute_version_placeholders(readme, version)
    return out_dir


def strip_external_font_links(readme_path: Path) -> None:
    """Remove Google Fonts tags from the packaged standalone README.

    The shared connector-docs template still references hosted fonts. A
    Plugins Library package must not make even its offline documentation
    issue third-party requests when a merchant opens README.html, so the
    Zen Cart build strips those tags and lets the CSS fall back to the
    system sans-serif stack.
    """
    html = readme_path.read_text(encoding="utf-8")
    stripped, count = re.subn(
        r"^[ \t]*<link\b[^>]*https://fonts\.(?:googleapis|gstatic)\.com[^>]*>[ \t]*\r?\n?",
        "",
        html,
        count=0,
        flags=re.IGNORECASE | re.MULTILINE,
    )
    if count:
        readme_path.write_text(stripped, encoding="utf-8", newline="\n")
        print(f"  stripped {count} external font link(s) from README.html")


def substitute_version_placeholders(readme_path: Path, version: str) -> None:
    """Replace documentation template version placeholders everywhere.

    The shared renderer substitutes {{VERSION}} in prose but historically not
    inside code blocks (download checksums and cron examples). The packaged
    README must never ship those braces to merchants, so the connector build
    performs a final substitution and validation regardless of renderer
    behavior.
    """
    html = readme_path.read_text(encoding="utf-8")
    rendered = html.replace("{{VERSION}}", version)
    if rendered != html:
        readme_path.write_text(rendered, encoding="utf-8", newline="\n")
        print("  substituted README.html version placeholders")


def normalize_packaged_readme_license(readme_path: Path) -> None:
    """Align the packaged documentation footer with the GPL license text."""
    html = readme_path.read_text(encoding="utf-8")
    normalized = html.replace(
        "All rights reserved.",
        'Distributed under GPL v2; see <a href="license.txt">license.txt</a>.',
    )
    if normalized != html:
        readme_path.write_text(normalized, encoding="utf-8", newline="\n")
        print("  normalized README.html footer to reference GPL v2")


def inject_docs_into_zip(zip_path: Path, doc_root: Path) -> int:
    """Append README.html, license.txt, and assets/ to an existing release zip."""
    written = 0
    with zipfile.ZipFile(zip_path, "a", zipfile.ZIP_DEFLATED) as zf:
        readme = doc_root / "README.html"
        zf.write(readme, "README.html")
        written += 1
        if LICENSE_TXT.exists():
            zf.write(LICENSE_TXT, "license.txt")
            written += 1
        else:
            print(f"  WARN: license.txt missing at {LICENSE_TXT}", file=sys.stderr)
        assets_dir = doc_root / "assets"
        if assets_dir.is_dir():
            for path in sorted(assets_dir.rglob("*")):
                if path.is_dir():
                    continue
                arcname = ("assets/" + path.relative_to(assets_dir).as_posix())
                zf.write(path, arcname)
                written += 1
    print(f"  injected {written} doc file(s) at zip root")
    return written


def validate_release_zip(
    zip_path: Path,
    connector_version: str,
    chatbot_version: str | None = None,
    require_docs: bool = True,
) -> None:
    """Fail the build unless the final zip matches the public package contract.

    The v1.3.117 Plugins Library rejection was partly a packaging failure: the
    submitted zip omitted SeekmodoAiChatbot even though the readme/changelog/
    manifest said it was included. Validation therefore runs after all docs are
    injected and before the sha256/signature sidecars are computed.
    """
    errors: list[str] = []
    with zipfile.ZipFile(zip_path, "r") as zf:
        names = set(zf.namelist())
        connector_manifest = f"zc_plugins/Seekmodo/{connector_version}/manifest.php"
        if connector_manifest not in names:
            errors.append(f"missing {connector_manifest}")

        if chatbot_version is None:
            discovered = discover_chatbot_version()
            chatbot_version = discovered[1] if discovered is not None else None
        if not chatbot_version:
            errors.append("no SeekmodoAiChatbot version tree discovered")
        else:
            chatbot_manifest = f"zc_plugins/SeekmodoAiChatbot/{chatbot_version}/manifest.php"
            if chatbot_manifest not in names:
                errors.append(f"missing {chatbot_manifest}")

        if "release-package.json" in names:
            errors.append("release-package.json must not be included in the merchant zip")

        if require_docs:
            if "README.html" not in names:
                errors.append("missing README.html")
            else:
                readme = zf.read("README.html").decode("utf-8", errors="replace")
                placeholders = sorted(set(re.findall(r"\{\{\s*[A-Z][A-Z0-9_]*\s*\}\}", readme)))
                if placeholders:
                    errors.append(
                        "README.html contains unrendered template placeholder(s): "
                        + ", ".join(placeholders)
                    )
            if "license.txt" not in names:
                errors.append("missing license.txt")

    if errors:
        raise RuntimeError("release zip validation failed: " + "; ".join(errors))
    print(f"  validated package contract ({len(names)} zip entries)")


def write_sha256_sidecar(zip_path: Path) -> tuple[Path, str]:
    """Write a `<zip>.sha256` sidecar in the GNU coreutils format and
    return (sidecar_path, hex_digest)."""
    h = hashlib.sha256()
    with zip_path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 16), b""):
            h.update(chunk)
    digest = h.hexdigest()
    sidecar = zip_path.with_suffix(zip_path.suffix + ".sha256")
    sidecar.write_text(
        f"{digest}  {zip_path.name}\n",
        encoding="utf-8",
        newline="\n",
    )
    print(f"  wrote {sidecar.relative_to(REPO_ROOT)} ({digest[:12]}...)")
    return sidecar, digest


def _b64url_nopad(b: bytes) -> str:
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode("ascii")


def _assert_production_pubkey(public_raw: bytes, key_path: Path) -> None:
    """Refuse to label a build as ``_RELEASE_SIGNING_KID`` unless the
    derived public key matches the pinned production ``x`` value."""
    got = _b64url_nopad(public_raw)
    if got != _RELEASE_SIGNING_PUB_X:
        raise SystemExit(
            f"ERROR: {key_path} derives public key x={got}, but "
            f"kid {_RELEASE_SIGNING_KID} requires x={_RELEASE_SIGNING_PUB_X}. "
            "Refusing to stamp the production kid onto a mismatched key "
            "(this is how v1.3.27..v1.3.30 shipped a wrong trust root)."
        )


def _resolve_signing_key_path() -> Path | None:
    """Resolve the on-disk release-signing private key path or None
    if we should fall back to an ephemeral keypair.  Honours
    RELEASE_SIGNING_KEY_PATH override, falls through to the canonical
    /etc/numinix path, then the legacy marketing-jwt path."""
    override = os.environ.get("RELEASE_SIGNING_KEY_PATH", "").strip()
    home = Path.home()
    candidates = [
        override,
        # Kid-namespaced paths (preferred).
        str(home / ".numinix" / f"release-signing-{_RELEASE_SIGNING_KID}.key"),
        f"/etc/numinix/release-signing-{_RELEASE_SIGNING_KID}.key",
        # Legacy unnamed paths (fallback for unrotated builders).
        _RELEASE_SIGNING_KEY_DEFAULT,
        _RELEASE_SIGNING_KEY_LEGACY,
        str(home / ".numinix" / "release-signing.key"),
    ]
    for raw in candidates:
        if not raw:
            continue
        p = Path(raw)
        if p.is_file():
            return p
    return None


def _decode_seed_bytes(raw: bytes, key_path: Path) -> bytes | None:
    """Try to interpret a key file's bytes as a 32-byte ed25519 seed.

    Recognized formats:
      - 32 bytes raw seed
      - 64 ASCII hex chars (32-byte seed, hex-encoded)
      - 44 ASCII base64 chars with padding, or 43 b64url-nopad chars

    Returns the 32-byte seed or None if the bytes don't fit any of
    these shapes (PEM and other formats are handled separately).
    """
    candidate = raw.strip()
    if len(candidate) == 32:
        return candidate
    if len(candidate) == 64:
        try:
            return bytes.fromhex(candidate.decode("ascii"))
        except (ValueError, UnicodeDecodeError):
            return None
    text = candidate.decode("ascii", errors="ignore")
    if len(text) in (43, 44) and re.fullmatch(r"[A-Za-z0-9+/_=-]+", text):
        pad = "=" * ((4 - len(text) % 4) % 4)
        try:
            decoded = base64.urlsafe_b64decode(text + pad)
        except Exception:
            try:
                decoded = base64.b64decode(text + pad)
            except Exception:
                return None
        return decoded if len(decoded) == 32 else None
    return None


def _load_or_generate_signing_key() -> tuple[Any, Any, str, str]:
    """Returns (signer, public_bytes_raw, key_source_label, kid).

    ``signer`` is an opaque object whose only contract is that it has
    a ``sign(bytes) -> bytes`` method returning the raw ed25519
    signature.  ``public_bytes_raw`` is the 32-byte raw ed25519 public
    key (suitable for vendoring into the plugin or publishing as a
    JWK ``x`` field).  ``key_source_label`` is one of
    the key id or ``"dev-ephemeral"`` so the manifest can flag
    unverifiable builds.

    Backend selection:
      1. cryptography (preferred) — handles PEM ed25519 keys *and*
         raw / hex / base64-encoded 32-byte seeds.
      2. pynacl (fallback) — handles raw / hex / base64 seeds only.
      3. ephemeral (dev fallback) — generates a fresh keypair so the
         pipeline keeps producing a sig, but flags the build as
         dev-only.

    The WP connector's ``tools/build_release.py`` accepts the same
    file formats; keep these two scripts in sync so an operator can
    use a single ``~/.numinix/release-signing-<kid>.key`` for both.
    """
    key_path = _resolve_signing_key_path()
    if _CRYPTO_BACKEND == "cryptography" and key_path is not None:
        raw = key_path.read_bytes()
        seed = _decode_seed_bytes(raw, key_path)
        if seed is not None:
            priv = Ed25519PrivateKey.from_private_bytes(seed)  # type: ignore[union-attr]
        else:
            try:
                priv = _crypto_serialization.load_pem_private_key(raw, password=None)
            except ValueError as exc:
                raise SystemExit(
                    f"ERROR: {key_path} is neither a 32-byte ed25519 seed "
                    f"(raw / hex / base64) nor a loadable PEM private key: {exc}"
                )
            if not isinstance(priv, Ed25519PrivateKey):  # type: ignore[arg-type]
                raise SystemExit(
                    f"ERROR: {key_path} is not an ed25519 PEM private key."
                )
        pub = priv.public_key().public_bytes(
            encoding=_crypto_serialization.Encoding.Raw,
            format=_crypto_serialization.PublicFormat.Raw,
        )
        _assert_production_pubkey(pub, key_path)

        class _CryptographySigner:
            def sign(self, data: bytes) -> bytes:
                return priv.sign(data)

        return (
            _CryptographySigner(),
            pub,
            _RELEASE_SIGNING_KID,
            _RELEASE_SIGNING_KID,
        )

    if _CRYPTO_BACKEND == "pynacl" and key_path is not None:
        raw = key_path.read_bytes()
        seed = _decode_seed_bytes(raw, key_path)
        if seed is None:
            if raw.strip().startswith(b"-----BEGIN"):
                raise SystemExit(
                    f"ERROR: PyNaCl backend cannot read PEM key {key_path}; "
                    "install `cryptography` on the build host."
                )
            raise SystemExit(
                f"ERROR: expected a 32-byte ed25519 seed (raw / hex / base64) at {key_path}."
            )
        signing = _NaclSigningKey(seed)  # type: ignore[misc]
        pub = bytes(signing.verify_key)
        _assert_production_pubkey(pub, key_path)

        class _NaclSigner:
            def sign(self, data: bytes) -> bytes:
                return signing.sign(data).signature  # type: ignore[no-any-return]

        return _NaclSigner(), pub, _RELEASE_SIGNING_KID, _RELEASE_SIGNING_KID

    # Dev-ephemeral fallback. Surface this loudly — production release
    # publication MUST NOT land here. The manifest entry carries a
    # `signed_with: dev-ephemeral` flag so release automation can refuse it.
    print(
        "  WARN: no release-signing key found; generating an ephemeral "
        "keypair for this build (manifest will be flagged dev-ephemeral)."
    )
    if _CRYPTO_BACKEND == "cryptography":
        ephemeral_priv = Ed25519PrivateKey.generate()  # type: ignore[union-attr]
        pub = ephemeral_priv.public_key().public_bytes(
            encoding=_crypto_serialization.Encoding.Raw,
            format=_crypto_serialization.PublicFormat.Raw,
        )

        class _CryptographyEphemeralSigner:
            def sign(self, data: bytes) -> bytes:
                return ephemeral_priv.sign(data)

        return _CryptographyEphemeralSigner(), pub, "dev-ephemeral", "dev-ephemeral"
    if _CRYPTO_BACKEND == "pynacl":
        signing = _NaclSigningKey.generate()  # type: ignore[union-attr]
        pub = bytes(signing.verify_key)

        class _NaclEphemeralSigner:
            def sign(self, data: bytes) -> bytes:
                return signing.sign(data).signature  # type: ignore[no-any-return]

        return _NaclEphemeralSigner(), pub, "dev-ephemeral", "dev-ephemeral"
    raise SystemExit(
        "ERROR: no ed25519 backend available — install either "
        "`cryptography` or `pynacl` on the build host."
    )


def write_detached_signature_for_zip(zip_path: Path, signer: Any) -> tuple[Path, str]:
    """Sign the zip's bytes and write a ``<zip>.sig`` sidecar.

    Returns ``(sidecar_path, signature_b64url_nopad)``. The signature is
    distribution provenance for operators and release automation; no part
    of the signing trust root is packaged into the plugin tree.
    """
    payload = zip_path.read_bytes()
    sig = signer.sign(payload)
    sig_b64 = _b64url_nopad(sig)
    sidecar = zip_path.with_suffix(zip_path.suffix + ".sig")
    sidecar.write_text(sig_b64 + "\n", encoding="utf-8", newline="\n")
    return sidecar, sig_b64


def update_manifest_json(
    manifest_path: Path,
    version: str,
    sha256: str,
    zip_basename: str,
    sig_b64: str | None = None,
    sig_kid: str | None = None,
    sig_source: str | None = None,
) -> None:
    """Update or create a `manifest.json` describing the latest release.

    Schema (Sprint 4 PR 1):

        {
          "platforms": {
            "zen_cart": {
              "latest": "1.0.7",
              "url": "https://seekmodo.com/plugins/seekmodo-zen-cart-v1.0.7.zip",
              "sha256": "...",
              "released_at": "2026-...",
              "release_notes_url": "https://seekmodo.com/plugins/zen-cart#changelog",
              "min_compatible_gateway": "0.1.0",
              "sig": "<base64url-nopad ed25519 signature of the zip's bytes>",
              "sig_kid": "marketing-2026-05",
              "signed_at": "2026-...",
              "signed_with": "seekmodo-2026-06-r2"
            }
          }
        }

    The `sig` / `sig_kid` / `signed_at` triple lets operators and release
    automation verify the downloaded zip against the published JWKS. The
    Plugins Library plugin never fetches this manifest or applies updates
    itself.

    `signed_with` is informational — production builds set it to the key id,
    dev-ephemeral builds set it to ``"dev-ephemeral"`` so publication
    automation can refuse them outright.
    """
    if manifest_path.is_file():
        try:
            data = json.loads(manifest_path.read_text(encoding="utf-8"))
        except json.JSONDecodeError:
            print(f"  WARN: {manifest_path} is not valid JSON; rewriting from scratch.")
            data = {}
    else:
        data = {}
    data.setdefault("platforms", {})
    bare_version = version.lstrip("v")
    now = dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds")
    entry: dict[str, Any] = {
        "latest": bare_version,
        "url": f"{DOWNLOAD_BASE}/{zip_basename}",
        "sha256": sha256,
        "released_at": now,
        "release_notes_url": "https://seekmodo.com/plugins/zen-cart#changelog",
        "min_compatible_gateway": MIN_COMPATIBLE_GATEWAY,
    }
    if sig_b64 is not None:
        entry["sig"] = sig_b64
        entry["signed_at"] = now
        if sig_kid:
            entry["sig_kid"] = sig_kid
        if sig_source:
            entry["signed_with"] = sig_source
    data["platforms"]["zen_cart"] = entry
    manifest_path.parent.mkdir(parents=True, exist_ok=True)
    manifest_path.write_text(
        json.dumps(data, indent=2) + "\n",
        encoding="utf-8",
        newline="\n",
    )
    print(f"  manifest.json updated for zen_cart v{bare_version}")


def publish_artifacts_locally(
    manifest_path: Path,
    zip_path: Path,
    sidecar_path: Path,
    sig_sidecar_path: Path,
) -> None:
    """Copy release zip + sidecars next to manifest.json (monorepo public/plugins/)."""
    plugins_dir = manifest_path.parent
    plugins_dir.mkdir(parents=True, exist_ok=True)
    shutil.copy2(zip_path, plugins_dir / zip_path.name)
    shutil.copy2(sidecar_path, plugins_dir / sidecar_path.name)
    shutil.copy2(sig_sidecar_path, plugins_dir / sig_sidecar_path.name)
    print(f"  published {zip_path.name} + sidecars -> {plugins_dir}")


def sync_version_history(repo_dir: Path, version: str) -> bool:
    """Update zen-cart/page.tsx VERSION_HISTORY from CHANGELOG.md."""
    if not SYNC_VERSION_HISTORY_SCRIPT.is_file():
        print(f"  WARN: {SYNC_VERSION_HISTORY_SCRIPT} missing; skipping VERSION_HISTORY sync")
        return False
    page = repo_dir / SEEKMODO_VERSION_HISTORY_PAGE_REL
    changelog = REPO_ROOT / "CHANGELOG.md"
    cmd = [
        sys.executable,
        str(SYNC_VERSION_HISTORY_SCRIPT),
        "--platform",
        "zen_cart",
        "--version",
        version.lstrip("v"),
        "--changelog",
        str(changelog),
        "--seekmodo-root",
        str(repo_dir),
        "--page",
        str(page),
    ]
    print("  $ " + " ".join(cmd))
    subprocess.run(cmd, check=True)
    return True


def auto_pr(
    zip_path: Path,
    sidecar_path: Path,
    version: str,
    sha256: str,
    seekmodo_token: str,
    sig_sidecar_path: Path | None = None,
    sig_b64: str | None = None,
    sig_kid: str | None = None,
    sig_source: str | None = None,
) -> None:
    """Clone numinix/seekmodo into a temp dir, drop the zip + sha256
    + updated manifest.json under services/marketing-site/public/
    plugins/, push a branch, and open + auto-merge a PR.

    Requires:
      - git + gh on PATH
      - GH_TOKEN / SEEKMODO_PUBLISH_TOKEN with `repo` scope on
        ``numinix/seekmodo`` (passed as `seekmodo_token`).
    """
    if not seekmodo_token:
        raise SystemExit("ERROR: --auto-pr needs SEEKMODO_PUBLISH_TOKEN env or --token")
    if shutil.which("gh") is None:
        raise SystemExit("ERROR: gh CLI not on PATH; required for --auto-pr.")

    bare_version = version.lstrip("v")
    branch = f"connector/publish-v{bare_version}"
    pr_title = f"connector: publish v{bare_version}"

    with tempfile.TemporaryDirectory(prefix="seekmodo-publish-") as tmpdir:
        tmp = Path(tmpdir)
        clone_url = f"https://x-access-token:{seekmodo_token}@github.com/{SEEKMODO_REPO}.git"
        repo_dir = tmp / "seekmodo"
        _run(["git", "clone", "--depth", "1", "--branch", SEEKMODO_DEFAULT_BRANCH, clone_url, str(repo_dir)])
        # Set committer identity for this clone — the workflow runs
        # without ambient git config.
        _run(["git", "-C", str(repo_dir), "config", "user.email", "release-bot@seekmodo.com"])
        _run(["git", "-C", str(repo_dir), "config", "user.name", "Seekmodo Release Bot"])
        _run(["git", "-C", str(repo_dir), "checkout", "-b", branch])

        plugins_dir = repo_dir / SEEKMODO_PLUGINS_DIR_REL
        plugins_dir.mkdir(parents=True, exist_ok=True)
        target_zip = plugins_dir / zip_path.name
        target_sha = plugins_dir / sidecar_path.name
        shutil.copy2(zip_path, target_zip)
        shutil.copy2(sidecar_path, target_sha)
        add_paths = [
            SEEKMODO_PLUGINS_DIR_REL + "/" + zip_path.name,
            SEEKMODO_PLUGINS_DIR_REL + "/" + sidecar_path.name,
            SEEKMODO_MANIFEST_REL,
        ]
        if sig_sidecar_path is not None and sig_sidecar_path.is_file():
            target_sig = plugins_dir / sig_sidecar_path.name
            shutil.copy2(sig_sidecar_path, target_sig)
            add_paths.append(SEEKMODO_PLUGINS_DIR_REL + "/" + sig_sidecar_path.name)
        manifest_target = repo_dir / SEEKMODO_MANIFEST_REL
        update_manifest_json(
            manifest_target,
            version=version,
            sha256=sha256,
            zip_basename=zip_path.name,
            sig_b64=sig_b64,
            sig_kid=sig_kid,
            sig_source=sig_source,
        )

        sync_version_history(repo_dir, version)
        add_paths.append(SEEKMODO_VERSION_HISTORY_PAGE_REL)

        _run(["git", "-C", str(repo_dir), "add", *add_paths])
        commit_msg = (
            f"connector: publish v{bare_version}\n\n"
            f"Auto-generated by github.com/numinix/seekmodo-zen-cart-connector "
            f"release pipeline on tag v{bare_version}.\n\n"
            f"- Drops the signed zip at "
            f"services/marketing-site/public/plugins/{zip_path.name} "
            f"({zip_path.stat().st_size:,} bytes, sha256 {sha256[:12]}...).\n"
            f"- Updates manifest.json's zen_cart.latest pointer.\n"
            f"- Syncs VERSION_HISTORY on the Zen Cart download page from CHANGELOG.md.\n\n"
            f"The seek-api01 deploy webhook will pick up this push and "
            f"redeploy the marketing site so the new download is "
            f"available at {DOWNLOAD_BASE}/{zip_path.name}."
        )
        _run(["git", "-C", str(repo_dir), "commit", "-m", commit_msg])
        _run(["git", "-C", str(repo_dir), "push", "-u", "origin", branch])

        gh_env = {"GH_TOKEN": seekmodo_token}
        _run(
            ["gh", "pr", "create",
             "--repo", SEEKMODO_REPO,
             "--base", SEEKMODO_DEFAULT_BRANCH,
             "--head", branch,
             "--title", pr_title,
             "--body", commit_msg],
            cwd=repo_dir,
            env=gh_env,
        )
        # Auto-merge: the seekmodo monorepo's main is protected only at
        # signed-tag level; the release-bot has admin merge rights.
        _run(
            ["gh", "pr", "merge",
             "--repo", SEEKMODO_REPO,
             "--merge",
             "--admin",
             "--delete-branch",
             branch],
            cwd=repo_dir,
            env=gh_env,
        )
        print(f"  PR opened + auto-merged into {SEEKMODO_REPO}@{SEEKMODO_DEFAULT_BRANCH}")


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--bump", choices=["patch", "minor", "major"], default=None,
                    help="Optional: bump the manifest version before zipping.")
    ap.add_argument("--manifest-path", default=None,
                    help="Path of a manifest.json to update with this release's "
                         "metadata. When omitted, no manifest is written.")
    ap.add_argument("--auto-pr", action="store_true",
                    help="After building, open + auto-merge a publish PR into "
                         f"{SEEKMODO_REPO}. Requires SEEKMODO_PUBLISH_TOKEN env.")
    ap.add_argument("--token", default=None,
                    help="Override SEEKMODO_PUBLISH_TOKEN. Mainly for local "
                         "smoke testing — leave empty in CI.")
    ap.add_argument("--skip-docs", action="store_true",
                    help="Emergency only: skip rendering README.html into the zip.")
    ap.add_argument("--skip-key-vendor", action="store_true",
                    help="Deprecated no-op retained for older operator runbooks. "
                         "Release signing keys are never vendored into the plugin tree.")
    args = ap.parse_args()

    print("== Build connector release ==")
    print(f"  plugin root: {PLUGIN_ROOT.relative_to(REPO_ROOT)}")
    print(f"  dist dir:    {DIST_DIR.relative_to(REPO_ROOT)}")
    print()

    validate_release_package_manifest()

    version_dir, triple = discover_current_version()
    print(f"-- current version: v{triple[0]}.{triple[1]}.{triple[2]} ({version_dir.relative_to(REPO_ROOT)})")

    if args.bump:
        new_triple = bump(triple, args.bump)
        new_version_str = f"v{new_triple[0]}.{new_triple[1]}.{new_triple[2]}"
        new_dir = PLUGIN_ROOT / new_version_str
        if new_dir.exists():
            print(f"ERROR: target dir {new_dir} already exists; remove it first.", file=sys.stderr)
            return 2
        shutil.copytree(version_dir, new_dir)
        write_manifest_version(new_dir / "manifest.php", new_triple)
        version_dir = new_dir
        version_str = new_version_str
        print(f"  bumped to {version_str}")
    else:
        version_str = f"v{triple[0]}.{triple[1]}.{triple[2]}"

    print()
    print(f"-- resolving release-signing keypair")
    signer, public_raw, sig_source, sig_kid = _load_or_generate_signing_key()
    if args.skip_key_vendor:
        print("  ignored deprecated --skip-key-vendor (signing keys are never vendored)")

    # v1.3.115 removed the in-plugin updater. A signing public key inside
    # zc_plugins is therefore not a defence-in-depth asset anymore; it is
    # updater residue and must never be reintroduced by a release build.
    # If a version tree was copied forward from an older release, drop the
    # stale generated artifact before zipping.
    vendored_pub = version_dir / "admin" / "release-signing.pub"
    if vendored_pub.is_file():
        vendored_pub.unlink()
        print(f"  removed legacy vendored updater key -> {vendored_pub.relative_to(REPO_ROOT)}")
    print(f"  kid={sig_kid}, source={sig_source}")

    print()
    vendor_sdk(version_dir)

    print()
    print(f"-- zipping {version_dir.relative_to(REPO_ROOT)} -> {version_str}.zip")
    zip_path = build_zip(version_dir, version_str)

    if not args.skip_docs:
        print()
        print("-- connector documentation")
        doc_root = render_connector_docs(version_str)
        try:
            inject_docs_into_zip(zip_path, doc_root)
        finally:
            shutil.rmtree(doc_root, ignore_errors=True)

    validate_release_zip(zip_path, version_str, require_docs=not args.skip_docs)

    print()
    print(f"-- sha256 sidecar")
    sidecar_path, digest = write_sha256_sidecar(zip_path)

    print()
    print(f"-- ed25519 detached signature")
    sig_sidecar_path, sig_b64 = write_detached_signature_for_zip(zip_path, signer)
    print(f"  wrote {sig_sidecar_path.relative_to(REPO_ROOT)} (key={sig_source}, kid={sig_kid})")

    if args.manifest_path:
        print()
        print(f"-- manifest.json @ {args.manifest_path}")
        update_manifest_json(
            Path(args.manifest_path),
            version=version_str,
            sha256=digest,
            zip_basename=zip_path.name,
            sig_b64=sig_b64,
            sig_kid=sig_kid,
            sig_source=sig_source,
        )
        publish_artifacts_locally(
            Path(args.manifest_path),
            zip_path,
            sidecar_path,
            sig_sidecar_path,
        )

    if args.auto_pr:
        print()
        print(f"-- auto-PR into {SEEKMODO_REPO}")
        token = args.token or os.environ.get("SEEKMODO_PUBLISH_TOKEN", "")
        auto_pr(
            zip_path=zip_path,
            sidecar_path=sidecar_path,
            version=version_str,
            sha256=digest,
            seekmodo_token=token,
            sig_sidecar_path=sig_sidecar_path,
            sig_b64=sig_b64,
            sig_kid=sig_kid,
            sig_source=sig_source,
        )

    print()
    print("Release ready.")
    print(f"  zip:        {zip_path}")
    print(f"  sha256:     {digest}")
    print(f"  signature:  {sig_b64[:16]}... (kid={sig_kid}, source={sig_source})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
