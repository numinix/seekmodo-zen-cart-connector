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


class BrowserEmulator:
    # Small cookie-accurate browser for overlapping-response tests.
    # requests.Session updates cookies synchronously per request, which makes it
    # impossible to apply an in-flight response's Set-Cookie only when that
    # response arrives. This class snapshots cookies when a request starts and
    # merges its Set-Cookie headers when it finishes, in completion order.

    def __init__(self) -> None:
        self._cookies: dict[str, str] = {}
        self._lock = threading.Lock()

    @staticmethod
    def set_cookie_headers(response: requests.Response) -> list[str]:
        raw_headers = getattr(response.raw, "headers", None)
        if raw_headers is not None and hasattr(raw_headers, "getlist"):
            return list(raw_headers.getlist("Set-Cookie"))
        header = response.headers.get("Set-Cookie")
        return [header] if header else []

    @staticmethod
    def cookie_pair(header: str) -> tuple[str, str] | None:
        pair = header.split(";", 1)[0]
        if "=" not in pair:
            return None
        name, value = pair.split("=", 1)
        name = name.strip()
        return (name, value.strip()) if name else None

    def _receive(self, response: requests.Response) -> None:
        for part in [*response.history, response]:
            for header in self.set_cookie_headers(part):
                pair = self.cookie_pair(header)
                if pair is None:
                    continue
                name, value = pair
                attributes = header.lower()
                deleted = "max-age=0" in attributes or "expires=thu, 01-jan-1970" in attributes
                with self._lock:
                    if deleted:
                        self._cookies.pop(name, None)
                    else:
                        self._cookies[name] = value

    def cookie(self, name: str) -> str:
        with self._lock:
            return self._cookies.get(name, "")

    def cookie_header(self) -> str:
        with self._lock:
            return "; ".join(f"{name}={value}" for name, value in self._cookies.items())

    def request(self, method: str, path: str, **kwargs) -> requests.Response:
        url = path if path.startswith(("http://", "https://")) else BASE + path.lstrip("/")
        headers = dict(session.headers)
        headers.update(kwargs.pop("headers", {}) or {})
        cookie_header = self.cookie_header()
        if cookie_header:
            headers["Cookie"] = cookie_header
        response = requests.request(
            method,
            url,
            headers=headers,
            auth=session.auth,
            timeout=kwargs.pop("timeout", 30),
            allow_redirects=kwargs.pop("allow_redirects", False),
            **kwargs,
        )
        self._receive(response)
        return response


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
    beside = threading.Thread(target=requests.get, args=(BASE + "index.php",), kwargs={
        "params": {"seekmodo_endpoint": "suggest", "q": f"{keyword} {attempt}", "seekmodo_nocache": "1"}, "cookies": session.cookies.copy(), "headers": dict(session.headers), "auth": session.auth, "timeout": 30,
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

# --- v1.5.7 rejection: a late suggestion must not undo a login -------------
# The gateway's slow mode keeps the suggest response in flight while the
# shopper logs in. Cookies are applied in response-arrival order: if the
# endpoint re-sends the pre-login zenid, the next page is a guest again.
login_setup = capture(make_login_customer="1").get("config") or {}
login_customer = login_setup.get("login_customer") or {}
check(bool(login_customer.get("id")), "login race: disposable customer created")
if login_customer.get("id"):
    browser = BrowserEmulator()
    browser.request("GET", "index.php", params={"main_page": "index"})
    prelogin_zenid = browser.cookie("zenid")
    check(prelogin_zenid != "", "login race: pre-login Zen Cart session cookie established")
    browser.request(
        "GET",
        "index.php",
        params={"main_page": "index", "action": "buy_now", "products_id": str(beta["id"])},
        headers={"Referer": BASE},
    )
    login_page = browser.request("GET", "index.php", params={"main_page": "login"})
    token_match = re.search(r"name=[\"']securityToken[\"'][^>]*value=[\"']([^\"']+)", login_page.text)
    if token_match is None:
        token_match = re.search(r"value=[\"']([^\"']+)[\"'][^>]*name=[\"']securityToken[\"']", login_page.text)
    check(token_match is not None, "login race: login form security token found")
    capture(mode="slow")
    try:
        if prelogin_zenid and token_match is not None:
            result: dict[str, requests.Response] = {}

            race_keyword = f"{keyword} login-race"

            def race_reached_gateway() -> bool:
                rows = capture().get("captures") or []
                for row in rows:
                    if row.get("path") == "/v1/suggest" and race_keyword in str(row.get("body", "")):
                        return True
                return False

            def run_suggest() -> None:
                # The legacy suggest endpoint is still a supported storefront
                # surface and is the one whose successful answer writes the
                # suggest attribution into the shopper session.
                result["response"] = browser.request(
                    "GET",
                    "index.php",
                    params={"seekmodo_endpoint": "suggest", "q": race_keyword, "seekmodo_nocache": "1"},
                    timeout=30,
                )

            slow_suggest = threading.Thread(target=run_suggest)
            slow_suggest.start()
            reached_gateway = False
            for _ in range(60):
                if race_reached_gateway():
                    reached_gateway = True
                    break
                time.sleep(0.05)
            login_response = browser.request(
                "POST",
                "index.php",
                params={"main_page": "login", "action": "process"},
                data={
                    "email_address": str(login_customer.get("email")),
                    "password": "zctest-login-password",
                    "securityToken": token_match.group(1),
                },
                timeout=30,
            )
            login_cookie = browser.cookie("zenid")
            overlapped = slow_suggest.is_alive()
            capture(mode="ok")
            slow_suggest.join()
            suggest_response = result.get("response")
            check(login_response.status_code in {301, 302, 303}, "login race: storefront login succeeded", f"status={login_response.status_code} body={login_response.text[:160]!r}")
            check(login_cookie != "" and login_cookie != prelogin_zenid, "login race: login regenerated the Zen Cart session cookie", f"pre={prelogin_zenid} post={login_cookie}")
            check(reached_gateway, "login race: suggestion reached the capture gateway before login")
            check(overlapped, "login race: suggestion was still in flight when login completed")
            if suggest_response is not None:
                try:
                    suggest_payload = suggest_response.json()
                except ValueError:
                    suggest_payload = {}
                check(suggest_payload.get("ok") is True, "login race: slow suggestion used the successful attribution-writing path", suggest_response.text[:240])
                stale_cookies = []
                for header in BrowserEmulator.set_cookie_headers(suggest_response):
                    pair = BrowserEmulator.cookie_pair(header)
                    if pair is not None and pair[0] == "zenid":
                        stale_cookies.append(header)
                check(stale_cookies == [], "login race: late suggestion does not send a session cookie", "; ".join(stale_cookies))
            else:
                check(False, "login race: slow suggestion response captured")
            check(browser.cookie("zenid") == login_cookie, "login race: browser remains on the post-login session", f"final={browser.cookie('zenid')} post={login_cookie}")
            account = browser.request("GET", "index.php", params={"main_page": "account"})
            check(account.status_code == 200, "login race: next account page load is still logged in", f"status={account.status_code} location={account.headers.get('Location', '')}")
            race_cart = browser.request("GET", "index.php", params={"main_page": "shopping_cart"}).text
            check(
                re.search(rf'<input[^>]*name="products_id\[\]"[^>]*value="{int(beta["id"])}"', race_cart) is not None,
                "login race: cart contents survive the late suggestion",
            )
    finally:
        capture(mode="ok")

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
