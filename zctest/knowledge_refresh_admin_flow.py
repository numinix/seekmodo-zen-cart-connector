"""zctest custom test (local): knowledge.refresh triggers on a real Zen Cart admin.

Drives EZ-Page add / edit / status toggle / delete and a Define Pages
Editor save through the testbed fixture admin, and checks every save still
redirects normally while the capture endpoint (installed by
zctest/knowledge_refresh_setup.php) records the signed knowledge.refresh
POST with the expected storefront URL. Gateway 500, 409, and a slow
gateway must not break or delay the admin save.
"""
from __future__ import annotations

import hashlib
import hmac
import json
import os
import re
import sys
import time
from html import unescape
from urllib.parse import parse_qs, urljoin, urlparse

import requests

BASE = os.environ["ZCTEST_BASE_URL"].rstrip("/") + "/"
ADMIN = os.environ["ZCTEST_ADMIN_URL"].rstrip("/") + "/"
TOKEN = hashlib.sha256(
    ("kr|" + os.environ["ZCTEST_RUN_ID"] + "|" + os.environ["ZCTEST_ADMIN_PASSWORD"]).encode()
).hexdigest()
SECRET = b"zctest-kr-secret"
CAPTURE = BASE + "zctest_kr_capture.php"

session = requests.Session()
session.headers["User-Agent"] = "numinix-zctest-kr/0.1"
if os.environ.get("ZCTEST_BASIC_USER"):
    session.auth = (os.environ["ZCTEST_BASIC_USER"], os.environ.get("ZCTEST_BASIC_PASSWORD", ""))

failures = 0


def check(ok: bool, label: str, detail: str = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {detail}" if detail and not ok else ""))
    if not ok:
        failures += 1


def security_token(markup: str) -> str:
    match = re.search(r'name="securityToken"\s+value="([^"]+)"', markup) or re.search(
        r'value="([^"]+)"\s+name="securityToken"', markup
    )
    return match.group(1) if match else ""


def capture(**params: str) -> dict:
    response = session.get(CAPTURE, params={"token": TOKEN, **params}, timeout=30)
    response.raise_for_status()
    return response.json()


def wait_for_capture(count_before: int, timeout: float = 25.0) -> list[dict]:
    deadline = time.time() + timeout
    while time.time() < deadline:
        rows = capture()["captures"]
        if len(rows) > count_before:
            return rows[count_before:]
        time.sleep(1)
    return []


def admin_post(query: str, data: dict) -> requests.Response:
    page = session.get(ADMIN + "index.php?cmd=ezpages", timeout=30)
    data = {"securityToken": security_token(page.text), **data}
    return session.post(ADMIN + "index.php?" + query, data=data, allow_redirects=False, timeout=60)


def assert_refresh(label: str, response: requests.Response, expected_url: str, answered: int, elapsed: float) -> None:
    location = response.headers.get("Location", "")
    check(response.status_code in (301, 302, 303), f"{label}: admin save redirects (HTTP {response.status_code})", location or response.text[:300])
    check("error" not in location.lower() and "login" not in location.lower(), f"{label}: redirect target is the normal page", location)
    check(elapsed < 6.0, f"{label}: admin response time {elapsed:.2f}s is not held by the gateway call")
    rows = wait_for_capture(before)
    check(len(rows) == 1, f"{label}: exactly one knowledge.refresh call captured", json.dumps(rows)[:500])
    if not rows:
        return
    row = rows[0]
    body = row.get("body", "")
    print(f"  captured: path={row.get('path')} body={body} answered={row.get('answered')} tenant={row.get('tenant')}")
    check(row.get("method") == "POST" and row.get("path") == "/v1/knowledge.refresh", f"{label}: POST /v1/knowledge.refresh")
    check(json.loads(body or "{}") == {"urls": [expected_url]}, f"{label}: body is {{\"urls\": [\"{expected_url}\"]}}", body)
    check(row.get("tenant") == "zctest-kr", f"{label}: tenant header")
    check(hmac.compare_digest(row.get("signature", ""), hmac.new(SECRET, body.encode(), hashlib.sha256).hexdigest()), f"{label}: HMAC signature matches body")
    check(int(row.get("answered", 0)) == answered, f"{label}: gateway answered HTTP {answered}")


def ezpage_fields(pages_id: int | None, title: str, html_text: str) -> dict:
    fields = {
        "pages_title[1]": title,
        "pages_html_text[1]": html_text,
        "page_open_new_window": "0",
        "status_visible": "1",
        "alt_url": "",
        "alt_url_external": "",
        "header_sort_order": "0",
        "sidebox_sort_order": "0",
        "footer_sort_order": "0",
        "toc_sort_order": "10",
        "mobile_sort_order": "0",
        "toc_chapter": "0",
        "status_header": "0",
        "status_sidebox": "0",
        "status_footer": "0",
        "status_toc": "1",
        "status_mobile": "0",
    }
    if pages_id is not None:
        fields["pages_id"] = str(pages_id)
    return fields


def timed(fn, *args):
    start = time.time()
    response = fn(*args)
    return response, time.time() - start


# --- login ----------------------------------------------------------------
login_url = ADMIN + "index.php?cmd=login"
page = session.get(login_url, timeout=30)
action = re.search(r'name="action"\s+value="([^"]*)"', page.text)
response = session.post(login_url, data={
    "securityToken": security_token(page.text),
    "action": action.group(1) if action else "do",
    "admin_name": os.environ["ZCTEST_ADMIN_USER"],
    "admin_pass": os.environ["ZCTEST_ADMIN_PASSWORD"],
}, timeout=60)
check(response.status_code == 200 and 'name="loginForm"' not in response.text, "admin login")
print(f"storefront base: {BASE}")
print(f"Zen Cart {os.environ.get('ZCTEST_ZEN_CART_VERSION')} / PHP {os.environ.get('ZCTEST_PHP_VERSION')}")

capture(mode="ok", clear="1")

# --- EZ-Page add ----------------------------------------------------------
before = len(capture()["captures"])
response, elapsed = timed(admin_post, "cmd=ezpages&action=insert", ezpage_fields(None, "KR test page", "<p>Knowledge refresh test page body.</p>"))
location = response.headers.get("Location", "")
ez_id = int((parse_qs(urlparse(unescape(location)).query).get("ezID") or ["0"])[0])
check(ez_id > 0, f"EZ-Page add created page id {ez_id}", location)
ez_url = BASE + f"index.php?main_page=page&id={ez_id}"
assert_refresh("EZ-Page add", response, ez_url, 200, elapsed)
storefront = session.get(ez_url, timeout=30)
check(storefront.status_code == 200 and "Knowledge refresh test page body." in storefront.text, "storefront URL serves the new EZ-Page content")

# --- EZ-Page edit ---------------------------------------------------------
before = len(capture()["captures"])
response, elapsed = timed(admin_post, "cmd=ezpages&action=update", ezpage_fields(ez_id, "KR test page edited", "<p>Edited body v2.</p>"))
assert_refresh("EZ-Page edit", response, ez_url, 200, elapsed)

# --- EZ-Page status toggle -----------------------------------------------
before = len(capture()["captures"])
response, elapsed = timed(admin_post, "cmd=ezpages&action=update_status", {"ezID": str(ez_id), "new_status": "0", "fieldName": "status_toc"})
assert_refresh("EZ-Page status toggle", response, ez_url, 200, elapsed)

# --- Define Pages Editor save --------------------------------------------
editor = session.get(ADMIN + "index.php?cmd=ezpages", timeout=30)
before = len(capture()["captures"])
start = time.time()
response = session.post(
    ADMIN + "index.php?cmd=define_pages_editor&lngdir=english&filename=define_page_2.php&action=save",
    data={"securityToken": security_token(editor.text), "file_contents": "<p>KR define page 2 edited.</p>"},
    allow_redirects=False,
    timeout=60,
)
assert_refresh("Define Pages save (define_page_2.php)", response, BASE + "index.php?main_page=page_2", 200, time.time() - start)
page2 = session.get(BASE + "index.php?main_page=page_2", timeout=30)
check("KR define page 2 edited." in page2.text, "storefront page_2 shows the saved define-page text")

# --- Gateway errors never break the save --------------------------------
for mode, answered, title in (("error", 500, "KR edited under gateway 500"), ("disabled", 409, "KR edited under gateway 409")):
    capture(mode=mode)
    before = len(capture()["captures"])
    response, elapsed = timed(admin_post, "cmd=ezpages&action=update", ezpage_fields(ez_id, title, f"<p>{title}</p>"))
    assert_refresh(f"EZ-Page edit with gateway {answered}", response, ez_url, answered, elapsed)
    shown = session.get(ez_url, timeout=30)
    check(title in unescape(shown.text), f"edit under gateway {answered} was saved (storefront shows new text)")

capture(mode="slow")
before = len(capture()["captures"])
response, elapsed = timed(admin_post, "cmd=ezpages&action=update", ezpage_fields(ez_id, "KR edited under slow gateway", "<p>slow</p>"))
location = response.headers.get("Location", "")
check(response.status_code in (301, 302, 303), f"EZ-Page edit with slow gateway: admin save redirects (HTTP {response.status_code})")
check(elapsed < 6.0, f"EZ-Page edit with slow gateway: admin response time {elapsed:.2f}s (gateway sleeps 12s)")
rows = wait_for_capture(before, timeout=30)
check(len(rows) == 1 and json.loads(rows[0]["body"]) == {"urls": [ez_url]}, "slow gateway still received the refresh call", json.dumps(rows)[:300])
time.sleep(14)  # let the 8s client timeout expire before the next step
check("KR edited under slow gateway" in unescape(session.get(ez_url, timeout=30).text), "edit under slow gateway was saved (storefront shows new text)")

# --- EZ-Page delete -------------------------------------------------------
capture(mode="ok")
before = len(capture()["captures"])
response, elapsed = timed(admin_post, "cmd=ezpages&action=deleteconfirm", {"ezID": str(ez_id)})
assert_refresh("EZ-Page delete", response, ez_url, 200, elapsed)
gone = session.get(ez_url, timeout=30)
check("KR edited under slow gateway" not in unescape(gone.text), "EZ-Page was deleted (storefront no longer shows it)")

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
