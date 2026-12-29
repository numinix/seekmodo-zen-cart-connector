"""zctest custom test (local): Plugins Library moderation storefront regressions.

Runs against the disposable fixture prepared by moderation_gateway_setup.php.
It verifies the four hot-path rejection modes that static tests cannot prove:

* mode=off leaves native Zen Cart ordering/results alone and emits no cloud call;
* a paired enforce-mode SERP starts with <!DOCTYPE, contains the click beacon
  exactly once after the doctype, and uses gateway relevance order;
* Zen Cart 2.2 disp_order choices reorder the rewritten listing using core
  semantics;
* malformed array-shaped request/cookie inputs do not add entries to PHP logs.

The harness additionally runs this test with check_logs=true, so any PHP
warning/notice written during the whole flow fails the cell even if an
assertion below does not name it.
"""
from __future__ import annotations

import hashlib
import hmac
import json
import os
import re
import sys
import threading
import time
from urllib.parse import urlencode

import requests

BASE = os.environ["ZCTEST_BASE_URL"].rstrip("/") + "/"
TOKEN = hashlib.sha256(
    ("sm|" + os.environ["ZCTEST_RUN_ID"] + "|" + os.environ["ZCTEST_ADMIN_PASSWORD"]).encode()
).hexdigest()
SECRET = b"zctest-sm-secret"
CAPTURE = BASE + "zctest_sm_capture.php"
ZC_VERSION = os.environ.get("ZCTEST_ZEN_CART_VERSION", "")

session = requests.Session()
session.headers["User-Agent"] = "numinix-zctest-sm-moderation/1.0"
if os.environ.get("ZCTEST_BASIC_USER"):
    session.auth = (os.environ["ZCTEST_BASIC_USER"], os.environ.get("ZCTEST_BASIC_PASSWORD", ""))

failures = 0


def check(ok: bool, label: str, detail: str = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {detail}" if detail and not ok else ""))
    if not ok:
        failures += 1


def capture(**params: str) -> dict:
    response = session.get(CAPTURE, params={"token": TOKEN, **params}, timeout=30)
    response.raise_for_status()
    return response.json()


def serp(keyword: str, extra: dict | None = None, headers: dict | None = None) -> requests.Response:
    params = {"main_page": "search_result", "keyword": keyword}
    if extra:
        params.update(extra)
    return session.get(BASE + "index.php", params=params, timeout=30, headers=headers or {})


def product_url(products_id: int) -> str:
    return BASE + "index.php?" + urlencode({"main_page": "product_info", "products_id": str(products_id)})


def get_with_extra_cookie(url: str, extra_cookie: str) -> requests.Response:
    """GET with one malformed cookie name added after requests prepares its jar.

    requests normally regenerates (and overwrites) a caller-supplied Cookie
    header from the session jar, so the malformed array-shaped cookie must be
    merged into the prepared header immediately before send.
    """
    prepared = session.prepare_request(requests.Request("GET", url))
    base_cookie = prepared.headers.get("Cookie", "")
    prepared.headers["Cookie"] = (base_cookie + "; " if base_cookie else "") + extra_cookie
    return session.send(prepared, timeout=30)


def serp_with_extra_cookie(keyword: str, extra_cookie: str, extra: dict | None = None) -> requests.Response:
    params = {"main_page": "search_result", "keyword": keyword}
    if extra:
        params.update(extra)
    return get_with_extra_cookie(BASE + "index.php?" + urlencode(params), extra_cookie)


def log_state() -> dict:
    rows = capture(logs="1").get("logs") or []
    return {
        str(row.get("path")): (row.get("size"), row.get("sha1"))
        for row in rows
        if isinstance(row, dict)
    }


def log_diff(before: dict, after: dict) -> str:
    changed = []
    for path in sorted(set(before) | set(after)):
        if before.get(path) != after.get(path):
            changed.append(path)
    return ",".join(changed)


def listing_html_section(html: str) -> str:
    match = re.search(r'id=["\']productlisting["\']', html, re.IGNORECASE)
    if match:
        return html[match.start():]
    return html


def observed_labels(html: str, products: dict) -> list[str]:
    section = listing_html_section(html)
    positions = []
    for label, info in products.items():
        pid = int(info.get("id", 0))
        pos = -1
        if pid > 0:
            match = re.search(r'products_id=' + re.escape(str(pid)) + r'(?!\d)', section, re.IGNORECASE)
            if match:
                pos = match.start()
        if pos < 0:
            name = str(info.get("name", ""))
            if name:
                pos = section.find(name)
        if pos >= 0:
            positions.append((pos, label))
    return [label for _, label in sorted(positions)]


def assert_order(label: str, html: str, expected: list[str], products: dict) -> None:
    observed = observed_labels(html, products)
    check(observed == expected, label, f"expected={expected} observed={observed}")


def assert_serp_html(label: str, html: str, beacon_required: bool) -> None:
    lower = html.lower()
    doctype = lower.find("<!doctype")
    beacon = html.find("pidFromHref")
    check(doctype >= 0, f"{label}: HTML includes a doctype")
    if beacon_required:
        check(beacon >= 0, f"{label}: click beacon is present")
    if beacon >= 0 and doctype >= 0:
        check(doctype < beacon, f"{label}: doctype precedes the click beacon", f"doctype={doctype} beacon={beacon} prefix={html[:100]!r}")
    check(not html.lstrip().lower().startswith("<script"), f"{label}: HTML does not start with a script")
    check(html.count("function pidFromHref") <= 1, f"{label}: click beacon emitted at most once", f"count={html.count('function pidFromHref')}")


def validate_search_captures(label: str, rows: list[dict], keyword: str) -> None:
    search_rows = [row for row in rows if row.get("path") == "/v1/search"]
    check(len(search_rows) >= 1, f"{label}: /v1/search reached the capture gateway", json.dumps(rows)[:500])
    if not search_rows:
        return
    row = search_rows[-1]
    body = str(row.get("body", ""))
    check(row.get("method") == "POST", f"{label}: search used POST")
    check(row.get("tenant") == "zctest-sm", f"{label}: tenant header")
    check(
        hmac.compare_digest(str(row.get("signature", "")), hmac.new(SECRET, body.encode(), hashlib.sha256).hexdigest()),
        f"{label}: search HMAC signature matches body",
    )
    try:
        payload = json.loads(body)
    except json.JSONDecodeError:
        payload = {}
    check(payload.get("q") == keyword or payload.get("query") == keyword or payload.get("keyword") == keyword,
          f"{label}: signed search body carries the shopper keyword", body[:500])

print(f"storefront base: {BASE}")
print(f"Zen Cart {ZC_VERSION} / PHP {os.environ.get('ZCTEST_PHP_VERSION')}")

initial = capture()
fixture = initial.get("fixture") or {}
products = fixture.get("products") or {}
keyword = str(fixture.get("keyword") or "sortprobe")
check(isinstance(products, dict) and {"alpha", "zeta", "beta"}.issubset(products.keys()), "controlled fixture metadata present")
if not isinstance(products, dict) or not {"alpha", "zeta", "beta"}.issubset(products.keys()):
    print("\nFAILED: controlled fixture metadata missing; run moderation_gateway_setup first")
    sys.exit(1)
expected_native = list(fixture.get("native") or ["beta", "zeta", "alpha"])
expected_relevance = list(fixture.get("relevance") or ["zeta", "alpha", "beta"])
expected_disp = fixture.get("disp_order") or {}

# --- Shared-php-fpm regression: legacy global APCu state must be ignored --
# Another fixture/storefront in this same cPanel pool may have written the
# pre-v1.4.0 fixed keys. Poison those exact slots for the whole flow. If the
# connector still reads them, the next mode=off/enforce assertions lose all
# gateway traffic just as the zc210 cells did after the zc211 HTTP-500 probe.
poisoned = capture(poison_apcu="1").get("apcu") or {}
if poisoned.get("available"):
    written = set(poisoned.get("written") or [])
    check("numinix.seekmodo.gateway_outage" in written, "shared APCu poison: legacy outage key written")
    check("numinix.seekmodo.circuit" in written, "shared APCu poison: legacy circuit key written")
else:
    print("SKIP: APCu is unavailable in this PHP cell; legacy-key poison probe not applicable")

# --- Defect 5: mode=off must leave native search untouched ----------------
capture(set_mode="off", mode="ok", clear="1")
response = serp(keyword)
check(response.status_code == 200, "mode off: SERP HTTP 200", f"status={response.status_code} url={response.url}")
html = response.text
assert_order("mode off: native products_sort_order result order", html, expected_native, products)
rows = capture().get("captures") or []
search_rows = [row for row in rows if row.get("path") == "/v1/search"]
check(len(search_rows) == 0, "mode off: no /v1/search cloud call", json.dumps(rows)[:500])
check(len(rows) == 0, "mode off: no Seekmodo gateway traffic at all", json.dumps(rows)[:500])
check("distinctSortCount" not in html, "mode off: no relevance sort-menu injection on native results")
assert_serp_html("mode off", html, beacon_required=False)

# --- Defect 4, unpaired/off inputs: hostile arrays must not write logs ----
before_logs = log_state()
probe_responses = []
probe_responses.append(("endpoint array", session.get(BASE + "index.php?seekmodo_endpoint%5B%5D=click", timeout=30)))
probe_responses.append(("suggest q array", session.post(
    BASE + "index.php?seekmodo_endpoint=rich-suggest",
    json={"q": ["array-shaped"]},
    timeout=30,
)))
probe_responses.append(("forget-me token array", session.post(
    BASE + "index.php?seekmodo_endpoint=forget-me",
    data=[("securityToken[]", "array-shaped")],
    timeout=30,
)))
alpha_id = int(products["alpha"]["id"])
probe_responses.append(("click handshake cookie array", get_with_extra_cookie(
    product_url(alpha_id),
    "numinix_sm_clk[x]=array-shaped",
)))
probe_responses.append(("invalid pairing callback", session.post(
    BASE + "index.php?seekmodo_endpoint=pair-callback",
    json={},
    timeout=30,
)))
for label, probe in probe_responses:
    check(probe.status_code < 500, f"hostile off-mode probe `{label}` does not produce HTTP 5xx", f"status={probe.status_code}")
time.sleep(1)
after_logs = log_state()
check(after_logs == before_logs, "hostile off-mode inputs add no PHP log entries", log_diff(before_logs, after_logs))

# --- Defect 3 + enforce relevance: paired SERP output and signed call -----
capture(set_mode="enforce", mode="ok", clear="1")
response = serp(keyword)
check(response.status_code == 200, "enforce: SERP HTTP 200", f"status={response.status_code} url={response.url}")
html = response.text
assert_order("enforce: gateway relevance result order", html, expected_relevance, products)
assert_serp_html("enforce relevance", html, beacon_required=True)
check("distinctSortCount" in html, "enforce: relevance sort-menu injection is present on rewritten results")
rows = capture().get("captures") or []
validate_search_captures("enforce relevance", rows, keyword)

# --- A suggestion request must not undo a change to the cart --------------
# Zen Cart saves the whole session when a request ends, so a slow request that
# started before the shopper added a product could drop the product again.
beta = products["beta"]
capture(mode="slow")
for attempt in range(3):
    beside = threading.Thread(target=requests.post, args=(BASE + "index.php?seekmodo_endpoint=rich-suggest",), kwargs={
        "json": {"q": f"{keyword} {attempt}"}, "cookies": session.cookies.copy(), "headers": dict(session.headers), "auth": session.auth, "timeout": 30,
    })
    beside.start()
    time.sleep(0.4)
    # From 2.2.3 Zen Cart takes cart links from the store's own pages only.
    session.get(BASE + "index.php", params={"main_page": "index", "action": "buy_now", "products_id": str(beta["id"])},
                headers={"Referer": BASE}, timeout=30)
    overlapped = beside.is_alive()
    beside.join()
    if overlapped:
        break
capture(mode="ok")
check(overlapped, "the product was added while a suggestion request ran")
cart = session.get(BASE + "index.php", params={"main_page": "shopping_cart"}, timeout=30).text
# An empty cart page can name the product too, so look for the cart line.
check(re.search(rf'<input[^>]*name="products_id\[\]"[^>]*value="{int(beta["id"])}"', cart) is not None, "a suggestion request does not undo a change to the cart")

# --- Defect 2: Zen Cart 2.2 disp_order choices must reorder results -------
series = tuple(int(part) for part in ZC_VERSION.split(".")[:2] if part.isdigit())
if len(series) >= 2 and series[:2] == (2, 2):
    menu_probe = serp(keyword, {"disp_order": "1"})
    check("disp_order" in menu_probe.text or "display_order" in menu_probe.text.lower(),
          "zc22: stock sort/display-order control is rendered")
    for value in ["1", "2", "3", "4", "5", "6", "7", "8", "99"]:
        response = serp(keyword, {"disp_order": value})
        check(response.status_code == 200, f"disp_order={value}: SERP HTTP 200", f"status={response.status_code}")
        expected = list(expected_disp.get(value) or [])
        check(len(expected) == 3, f"disp_order={value}: fixture expectation exists")
        if expected:
            assert_order(f"disp_order={value}: core ordering semantics", response.text, expected, products)
        assert_serp_html(f"disp_order={value}", response.text, beacon_required=True)
    # A choice that matches the store's own default is still the shopper's choice.
    capture(set_default_sort="3")
    assert_order("store default 3, disp_order=3: price order", serp(keyword, {"disp_order": "3"}).text, list(expected_disp["3"]), products)
    assert_order("store default 3, disp_order=8: store sort order", serp(keyword, {"disp_order": "8"}).text, expected_native, products)
    assert_order("store default 3, no choice: relevance", serp(keyword).text, expected_relevance, products)
    capture(set_default_sort="")
else:
    print(f"SKIP: disp_order dropdown assertions are ZC 2.2.x-only (cell is {ZC_VERSION})")

# --- Fallback/advisory: native fallback must not get relevance sort UI ----
capture(mode="error", clear="1")
response = serp(keyword, {"seekmodo_nocache": "1"})
check(response.status_code == 200, "gateway error fallback: SERP HTTP 200", f"status={response.status_code}")
html = response.text
assert_order("gateway error fallback: native order preserved", html, expected_native, products)
check("distinctSortCount" not in html, "gateway error fallback: no relevance links injected into native results")
assert_serp_html("gateway error fallback", html, beacon_required=True)
rows = capture().get("captures") or []
validate_search_captures("gateway error fallback", rows, keyword)
error_rows = [row for row in rows if row.get("path") == "/v1/search" and int(row.get("answered", 0)) == 500]
check(len(error_rows) >= 1, "gateway error fallback: capture endpoint really answered HTTP 500")
capture(mode="ok")

# --- Defect 4, paired-mode cookies: malformed arrays must not write logs --
before_logs = log_state()
paired_probes = []
paired_probes.append(("ltr cookie array", serp_with_extra_cookie(
    keyword,
    "sm_ltr[x]=array-shaped",
    {"seekmodo_nocache": "1"},
)))
paired_probes.append(("category redirect keyword cookie array", serp_with_extra_cookie(
    keyword,
    "_sm_rd_kw[x]=array-shaped",
    {"seekmodo_nocache": "1"},
)))
paired_probes.append(("click handshake cookie array", get_with_extra_cookie(
    product_url(alpha_id),
    "numinix_sm_clk[x]=array-shaped",
)))
for label, probe in paired_probes:
    check(probe.status_code < 500, f"hostile paired probe `{label}` does not produce HTTP 5xx", f"status={probe.status_code}")
time.sleep(1)
after_logs = log_state()
check(after_logs == before_logs, "hostile paired inputs add no PHP log entries", log_diff(before_logs, after_logs))

# Leave the fixture in the moderator's off-state posture for any later
# generic page sweeps; the cell is destroyed immediately after this stage.
# Also remove the exact legacy poison keys so a broken future connector does
# not turn this diagnostic into confusing cross-cell fallout.
capture(set_mode="off", mode="ok", unpoison_apcu="1")

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
