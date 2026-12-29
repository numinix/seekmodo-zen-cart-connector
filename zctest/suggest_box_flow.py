"""zctest browser test (local): the suggestion box under the store's search field.

Types a search word in Chromium with the stand-in gateway answering, then opens
a suggested product. Any script error on the storefront fails the test.
"""
from __future__ import annotations

import hashlib
import os
import sys

from playwright.sync_api import sync_playwright

BASE = os.environ["ZCTEST_BASE_URL"].rstrip("/") + "/"
TOKEN = hashlib.sha256(
    ("sm|" + os.environ["ZCTEST_RUN_ID"] + "|" + os.environ["ZCTEST_ADMIN_PASSWORD"]).encode()
).hexdigest()
failures = 0


def check(ok: bool, label: str, detail: object = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {detail}" if detail and not ok else ""))
    if not ok:
        failures += 1


with sync_playwright() as p:
    browser = p.chromium.launch()
    options: dict = {
        "viewport": {"width": 1360, "height": 1000},
        "ignore_https_errors": True,
        # Zen Cart gives no session to a browser that calls itself headless.
        "user_agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
    }
    if os.environ.get("ZCTEST_BASIC_USER"):
        options["http_credentials"] = {
            "username": os.environ["ZCTEST_BASIC_USER"],
            "password": os.environ.get("ZCTEST_BASIC_PASSWORD", ""),
        }
    page = browser.new_context(**options).new_page()
    page.set_default_timeout(30000)
    errors: list[str] = []
    page.on("pageerror", lambda error: errors.append(str(error)))

    capture = f"{BASE}zctest_sm_capture.php?token={TOKEN}"
    fixture = page.request.get(capture + "&set_mode=enforce&mode=ok&clear=1").json()["fixture"]
    page.goto(BASE)
    box = page.locator("input[name=keyword]:visible").first
    box.click()
    box.press_sequentially(str(fixture["keyword"]), delay=60)
    names = [str(product["name"]) for product in fixture["products"].values()]
    for name in names:
        suggestion = page.get_by_text(name).locator("visible=true").first
        try:
            suggestion.wait_for(timeout=10000)
            check(True, f"{name} is suggested")
        except Exception as error:
            check(False, f"{name} is suggested", str(error)[:300])
    page.screenshot(path=os.path.join(os.environ["ZCTEST_ARTIFACT_DIR"], "suggest-box.png"))
    if failures == 0:
        suggestion.click()
        page.wait_for_url("**products_id=*")
        check(names[-1] in page.locator("h1").first.inner_text(), "a suggestion opens its product", page.url)
    check(errors == [], "no script errors on the storefront", errors)
    page.request.get(capture + "&set_mode=off&mode=ok&clear=1")
    browser.close()

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)