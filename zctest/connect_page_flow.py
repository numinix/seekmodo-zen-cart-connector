"""zctest browser test (local): the Connect to Seekmodo page as a store owner uses it.

Covers the v1.4.0 Plugins Library rejection: the Overview opened blank because
of a script error. Loads the real admin page in Chromium, opens every section,
saves from a tile and from Settings, and sends array values where one value
belongs. Any script error fails the test; the harness fails the cell when the
flow adds a PHP log entry.
"""
from __future__ import annotations

import os
import sys

from playwright.sync_api import sync_playwright

ADMIN = os.environ["ZCTEST_ADMIN_URL"].rstrip("/") + "/"
ARTIFACTS = os.environ["ZCTEST_ARTIFACT_DIR"]
SECTIONS = [
    "overview", "analytics", "settings", "search-ranking", "typeahead", "recommendations",
    "chat", "vehicle-fitment", "merchandising", "install", "indexing",
]
failures = 0


def check(ok: bool, label: str, detail: object = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {detail}" if detail and not ok else ""))
    if not ok:
        failures += 1


with sync_playwright() as p:
    browser = p.chromium.launch()
    options: dict = {"viewport": {"width": 1360, "height": 1000}, "ignore_https_errors": True}
    if os.environ.get("ZCTEST_BASIC_USER"):
        options["http_credentials"] = {
            "username": os.environ["ZCTEST_BASIC_USER"],
            "password": os.environ.get("ZCTEST_BASIC_PASSWORD", ""),
        }
    page = browser.new_context(**options).new_page()
    page.set_default_timeout(30000)

    page.goto(ADMIN + "index.php?cmd=login")
    page.fill('input[name^="admin_name"]', os.environ["ZCTEST_ADMIN_USER"])
    page.fill('input[name="admin_pass"]', os.environ["ZCTEST_ADMIN_PASSWORD"])
    page.press('input[name="admin_pass"]', "Enter")
    page.wait_for_load_state("load")

    errors: list[str] = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.on("dialog", lambda dialog: dialog.accept())
    page.goto(ADMIN + "index.php?cmd=numinix_seekmodo_connect")
    root = page.locator("#sm-admin-root")

    check("Storefront Features" in root.inner_text(), "Overview draws", errors)
    check(page.evaluate("document.compatMode") == "CSS1Compat", "page is in standards mode")
    check(page.evaluate("document.documentElement.lang") != "", "page declares a language")
    tile = root.locator('.sm-kpi:has([data-nav="chat"])')
    check(tile.count() == 1 and tile.locator("input").count() == 0, "Ask AI & Chat tile has no switch")
    paired = page.evaluate("window.__SEEKMODO_ADMIN__.isPaired")
    pair_forms = root.locator('form:has(input[name="action"][value="pair"])').count()
    check(paired or pair_forms > 0, "an unpaired store sees the pairing form")
    page.screenshot(path=os.path.join(ARTIFACTS, "connect-overview.png"), full_page=True)
    root.locator("#sm-mode-pill").click()
    check(root.locator('.sm-mode-menu [data-mode="shadow"]').is_visible(), "Search Mode menu opens")
    page.keyboard.press("Escape")

    for section in SECTIONS:
        root.locator(f'.sm-nav-item[data-nav="{section}"]').click()
        current = root.locator(".sm-nav-item[aria-current]").get_attribute("data-nav")
        check(current == section and len(root.inner_text()) > 300, f"section {section} draws", errors)
        if section in ("typeahead", "chat"):
            page.screenshot(path=os.path.join(ARTIFACTS, f"connect-{section}.png"), full_page=True)

    # A tile switch and a section form both save, and the message names this store.
    root.locator('.sm-nav-item[data-nav="overview"]').click()
    switch = '[data-tile-toggle="recommendations.enabled"]'
    before = root.locator(switch).is_checked()
    for expected in (not before, before):
        with page.expect_response(lambda r: "sm_api=1" in r.url) as saved:
            root.locator(f"label:has({switch})").click()
        check(saved.value.json().get("ok") is True, "tile switch saves")
        page.locator(".sm-toast.show", has_text="Settings saved in this store").wait_for()
        page.reload()
        check(root.locator(switch).is_checked() is expected, f"tile switch is {expected} after a reload")
    root.locator('.sm-nav-item[data-nav="settings"]').click()
    root.locator('[data-bind="settings.index_schedule"]').select_option("hourly")
    with page.expect_response(lambda r: "sm_api=1" in r.url) as saved:
        root.locator('[data-save="settings"]').click()
    check(saved.value.json().get("ok") is True, "Settings saves")
    page.locator(".sm-toast.show", has_text="Settings saved in this store").wait_for()

    # Arrays where one value belongs are refused, and stored settings stay as they were.
    call = """([action, payload]) => fetch(window.__SEEKMODO_ADMIN__.apiUrl, {
        method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, payload, securityToken: window.__SEEKMODO_ADMIN__.securityToken})
    }).then(r => r.json())"""
    for label, action, payload in (
        ("section", "settings_save", {"section": ["serp"], "data": {}}),
        ("section on restore", "settings_restore_default", {"section": ["serp"]}),
        ("mode", "mode_set", {"mode": ["off"]}),
        ("kind", "merchandising_list", {"kind": ["synonyms"]}),
        ("text setting", "settings_save", {"section": "serp", "data": {"custom_css": ["x"], "empty_headline": ["x"]}}),
        ("nested setting", "settings_save", {"section": "recommendations", "data": {"placements": {"pdp_related": {"heading": ["x"]}}}}),
        ("whole configuration", "settings_save", {"config": {"typeahead": {"accent_color": ["x"], "placeholder": ["x"]}}}),
    ):
        check(page.evaluate(call, [action, payload]).get("ok") is False, f"array {label} is refused")
    page.reload()
    config = page.evaluate("window.__SEEKMODO_ADMIN__.config")
    check(config["settings"]["index_schedule"] == "hourly", "refused requests did not reset settings", config["settings"])

    check(errors == [], "no script errors on the page", errors)
    browser.close()

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
