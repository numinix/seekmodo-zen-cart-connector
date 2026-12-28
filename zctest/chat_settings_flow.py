"""zctest browser test (local): the chatbot settings pages as a store owner uses them.

Zen Cart HTML-encodes posted fields it does not know. Text saved here must come
back as typed, also after a second save. Rebuild KB must work from the button.
"""
from __future__ import annotations

import os
import sys
import time
from urllib.parse import quote

from playwright.sync_api import Error, Page, Route, sync_playwright

ADMIN = os.environ["ZCTEST_ADMIN_URL"].rstrip("/") + "/"
ARTIFACTS = os.environ["ZCTEST_ARTIFACT_DIR"]
TYPED = "Tom & Jerry's <b>\"best\"</b> &amp; more"
failures = 0


def check(ok: bool, label: str, detail: object = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {detail}" if detail and not ok else ""))
    if not ok:
        failures += 1


def submit(page: Page, action: str) -> None:
    page.locator(f'form:has(input[name="action"][value="{action}"]) button[type="submit"]').first.click()
    page.wait_for_load_state("load")


def fetch_with_retries(route: Route) -> None:
    """Zen Cart's admin loads jQuery from an outside host, which sometimes drops a request."""
    for _ in range(4):
        try:
            response = route.fetch(timeout=10000)
            if response.ok:
                route.fulfill(response=response)
                return
            reason: object = response.status
        except Error as error:
            reason = ascii(str(error).split("\n")[0])
        print(f"INFO: download of {route.request.url} failed -- {reason}")
        time.sleep(2)
    route.abort()


with sync_playwright() as p:
    browser = p.chromium.launch()
    options: dict = {"viewport": {"width": 1360, "height": 1000}, "ignore_https_errors": True}
    if os.environ.get("ZCTEST_BASIC_USER"):
        options["http_credentials"] = {
            "username": os.environ["ZCTEST_BASIC_USER"],
            "password": os.environ.get("ZCTEST_BASIC_PASSWORD", ""),
        }
    page = browser.new_context(**options).new_page()
    page.set_default_timeout(60000)
    page.route("https://code.jquery.com/**", fetch_with_retries)
    errors: list[str] = []
    page.on("pageerror", lambda error: errors.append(str(error)))

    page.goto(ADMIN + "index.php?cmd=login")
    page.fill('input[name^="admin_name"]', os.environ["ZCTEST_ADMIN_USER"])
    page.fill('input[name="admin_pass"]', os.environ["ZCTEST_ADMIN_PASSWORD"])
    page.press('input[name="admin_pass"]', "Enter")
    page.wait_for_load_state("load")

    for cmd, fields in (
        ("seekmodo_ai_chatbot_settings", ("widget_greeting", "system_prompt", "additional_rules")),
        ("seekmodo_ai_chatbot_mail", ("imap_user",)),
    ):
        url = ADMIN + "index.php?cmd=" + cmd
        page.goto(url)
        before = {name: page.input_value(f'[name="{name}"]') for name in fields}
        for name in fields:
            page.fill(f'[name="{name}"]', TYPED)
        for save in ("first", "second"):
            submit(page, "save")
            page.goto(url)
            for name in fields:
                value = page.input_value(f'[name="{name}"]')
                check(value == TYPED, f"{cmd} {name} is as typed after the {save} save", value)
        for name, value in before.items():
            page.fill(f'[name="{name}"]', value)
        submit(page, "save")

    page.goto(ADMIN + "index.php?cmd=seekmodo_ai_chatbot_settings")
    submit(page, "rebuild_kb")
    message = page.locator(".nmx-alert", has_text="KB").first.inner_text()
    check("Compiled" in message and "failed" not in message, "Rebuild KB works from its button", message)
    page.screenshot(path=os.path.join(ARTIFACTS, "chat-settings-kb.png"))

    page.goto(ADMIN + "index.php?cmd=seekmodo_ai_chatbot_chats&q=tea")
    check(errors == [], "no script errors on the chatbot pages", errors)

    # Last, and without the script error check: the fixture server's firewall refuses
    # every file a page asks for while the page's address holds a script tag.
    page.goto(ADMIN + "index.php?cmd=seekmodo_ai_chatbot_chats&q=" + quote("</script><script>window.zctestInjected=1</script>"))
    check(page.evaluate("typeof window.zctestInjected") == "undefined", "chat search text cannot run as a script")
    check(page.evaluate("typeof window.SeekmodoChatConsoleConfig") == "object", "chat console starts with that search")
    browser.close()

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
