"""zctest browser test (local): exact year-range selection in the vehicle picker."""
from __future__ import annotations

import hashlib
import json
import os
import sys
import urllib.parse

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
    resolve_urls: list[str] = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.on("response", lambda response: resolve_urls.append(response.url) if "vehicle_action=resolve" in response.url else None)

    capture = f"{BASE}zctest_sm_capture.php?token={TOKEN}"
    setup = page.request.get(capture + "&set_mode=enforce&mode=ok&clear=1&set_fitment=1").json()
    check(setup.get("config", {}).get("fitment") is True, "fixture fitment picker enabled", setup)

    page.goto(BASE)
    year = page.locator("#seekmodo-vehicle select[aria-label='Year']")
    make = page.locator("#seekmodo-vehicle select[aria-label='Make']")
    model = page.locator("#seekmodo-vehicle select[aria-label='Model']")
    year.wait_for(state="visible", timeout=10000)
    page.wait_for_function(
        "document.querySelector('#seekmodo-vehicle select[aria-label=Year]')?.options.length === 3",
        timeout=10000,
    )
    years = year.locator("option").evaluate_all("(els) => els.map((o) => ({value: o.value, label: o.textContent}))")
    values = [str(row["value"]) for row in years]
    labels = [str(row["label"]) for row in years]
    check("2007-2008" in values and "2007-2012" in values, "overlapping range options keep distinct values", years)
    check("2007-2008" in labels and "2007-2012" in labels, "overlapping range labels are shown", years)

    year.select_option("2007-2012")
    page.wait_for_function(
        "document.querySelector('#seekmodo-vehicle select[aria-label=Make]')?.options.length === 2",
        timeout=10000,
    )
    make.select_option(label="Honda")
    page.wait_for_function(
        "document.querySelector('#seekmodo-vehicle select[aria-label=Model]')?.options.length === 2",
        timeout=10000,
    )
    model.select_option(label="Civic")

    chosen = page.locator("#seekmodo-vehicle .seekmodo-vehicle__name")
    chosen.wait_for(state="visible", timeout=10000)
    check(chosen.inner_text() == "2007-2012 Honda Civic", "chosen vehicle label keeps the selected range", chosen.inner_text())
    check(any("year_end=2012" in url and "year=2007" in url for url in resolve_urls), "resolve request carries the selected end year", resolve_urls)

    cookies = page.evaluate("document.cookie")
    raw_vehicle = ""
    for part in cookies.split("; "):
        if part.startswith("seekmodo_vehicle="):
            raw_vehicle = part.split("=", 1)[1]
    try:
        selected = json.loads(urllib.parse.unquote(raw_vehicle))
    except Exception:
        selected = {}
    check(selected.get("vehicle_id") == 902, "selected cookie uses the exact 2007-2012 vehicle", selected)

    captures = page.request.get(capture).json().get("captures", [])
    lookup_ids = []
    picker_calls = 0
    for row in captures:
        path = str(row.get("path", ""))
        if path == "/v1/vehicles.picker.options":
            picker_calls += 1
        if path != "/v1/vehicle.taxonomy.lookup":
            continue
        try:
            lookup_ids.append(json.loads(str(row.get("body", "{}"))).get("vehicle_id"))
        except Exception:
            pass
    check(picker_calls >= 2, "picker option calls reached the gateway stand-in", picker_calls)
    check(901 in lookup_ids and 902 in lookup_ids, "overlapping candidate taxonomy rows were compared", lookup_ids)

    page.screenshot(path=os.path.join(os.environ["ZCTEST_ARTIFACT_DIR"], "vehicle-picker-exact-range.png"))
    check(errors == [], "no script errors on the storefront", errors)
    page.request.get(capture + "&set_fitment=0&mode=ok&clear=1")
    browser.close()

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
