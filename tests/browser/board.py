"""실제 브라우저로 가입, 메일 확인 버튼, 글쓰기, 삭제 확인 창을 검사합니다.

docker compose up으로 앱과 Mailpit을 먼저 실행하세요. 설치된 Chrome을 사용합니다.
"""
import json
import os
import re
import secrets
import time
import urllib.parse
import urllib.request

from playwright.sync_api import expect, sync_playwright

BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8088")
MAILPIT = os.environ.get("MAILPIT_URL", "http://127.0.0.1:8025")


def mail_link(address):
    """받은 메일함에서 이 주소로 온 메일의 링크를 꺼냅니다."""
    query = urllib.parse.urlencode({"query": f"to:{address}"})
    for _ in range(50):
        found = json.load(urllib.request.urlopen(f"{MAILPIT}/api/v1/search?{query}"))["messages"]
        if found:
            text = json.load(urllib.request.urlopen(f"{MAILPIT}/api/v1/message/{found[0]['ID']}"))["Text"]
            return re.search(r"https?://\S+token=[a-f0-9]{64}", text).group()
        time.sleep(0.2)
    raise AssertionError(f"No mail for {address}")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel=os.environ.get("BROWSER_CHANNEL", "chrome"))
    page = browser.new_page()
    problems = []
    page.on("pageerror", lambda error: problems.append(str(error)))
    page.on("console", lambda message: problems.append(message.text) if message.type == "error" else None)

    login_id = "e2e_" + secrets.token_hex(4)
    password = secrets.token_urlsafe(12)
    page.goto(BASE + "/signup")
    for name, value in {"loginId": login_id, "displayName": "브라우저", "email": f"{login_id}@example.test",
                        "password": password, "passwordConfirm": password}.items():
        page.fill(f"[name={name}]", value)
    page.click("main button[type=submit]")
    expect(page.locator(".flash")).to_contain_text("가입을 마쳤습니다")

    # 메일 검사기가 먼저 열어도 링크는 살아 있어야 합니다.
    link = mail_link(f"{login_id}@example.test")
    urllib.request.urlopen(link).read()
    page.goto(link)
    page.get_by_role("button", name="이메일 인증").click()
    expect(page.locator(".flash")).to_contain_text("인증을 마쳤습니다")
    print("[PASS] signup and e-mail confirmation button")

    page.goto(BASE + "/posts/new")
    page.fill("[name=title]", f"브라우저 {login_id}")
    page.fill("[name=body]", "본문")
    page.click("main button[type=submit]")
    page.fill("[name=body]", "댓글")
    page.click(".comment-form button")
    expect(page.locator(".comment-body")).to_have_text("댓글")
    print("[PASS] writing a post and a comment")

    dialogs = []
    page.once("dialog", lambda dialog: (dialogs.append(dialog.message), dialog.dismiss()))
    page.click(".post-actions button.danger")
    page.reload()
    expect(page.locator(".post-body")).to_have_text("본문")
    page.once("dialog", lambda dialog: (dialogs.append(dialog.message), dialog.accept()))
    page.click(".post-actions button.danger")
    expect(page.locator(".flash")).to_have_text("글을 삭제했습니다.")
    assert dialogs == ["이 글과 댓글을 모두 삭제할까요?"] * 2, dialogs
    print("[PASS] deleting asks first and can be cancelled")

    assert problems == [], problems
    print("[PASS] no script or CSP errors")
    browser.close()
