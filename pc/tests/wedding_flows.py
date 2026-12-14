"""在本机构建产物中模拟备婚和演播台接口，运行时不访问业务服务。"""

from playwright.sync_api import sync_playwright
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
import json
import sys

dist = Path(
    sys.argv[1] if len(sys.argv) > 1 else Path(__file__).parents[1] / "dist"
).resolve()
if not (dist / "wedding-prep/index.html").is_file():
    raise SystemExit("请先在 pc 目录运行 npm run build:check")


with sync_playwright() as p:
    browser = p.chromium.launch(headless=True)
    page = browser.new_page()
    page.set_default_timeout(4500)
    errors = []
    page.on("pageerror", lambda err: errors.append(str(err)))
    a, b = "a" * 32, "b" * 32
    pending = []
    saves = []

    def data(name, body):
        token = body.get("token")
        if name == "coupleHub":
            return dict(workspace={"groom_name": token[0]}, order={})
        if name == "coupleTimeline":
            return {"nodes": []}
        if name in ["saveSpeech", "materialsAndSpeeches"]:
            return {
                "materials": {},
                "speeches": {
                    "submissions": [
                        {
                            "speech_role": "groom_vow",
                            "content_text": body.get(
                                "content_text", token[0] + "-original"
                            ),
                            "image_urls": [],
                            "role_label": "新郎誓言",
                            "submitted": True,
                        }
                    ]
                },
            }
        return {}

    def handle(route):
        r = route.request
        u = urlsplit(r.url)
        file = dist / u.path.removeprefix("/pc/").lstrip("/")
        if file.is_dir():
            file = file / "index.html"
        if file.is_file() and dist in file.resolve().parents:
            route.fulfill(path=file)
            return
        body = {k: v[0] for k, v in parse_qs(u.query).items()}
        if r.post_data:
            body.update(json.loads(r.post_data))
        name = u.path.split("/")[-1]
        response = {"code": 1, "data": data(name, body)}
        if name == "saveSpeech":
            saves.append(body)
            if body["token"] == a:
                pending.append((route, response))
                return
        route.fulfill(json=response)

    page.route("**/*", handle)
    try:
        page.goto("http://localhost/pc/wedding-prep/?tab=speech&token=" + a)
        area = page.locator(".speech-workbench textarea")
        area.wait_for()
        assert area.input_value() == "a-original"
        area.fill("A draft")
        page.locator(".prep-tab").nth(0).click()
        page.keyboard.press("Control+s")
        page.locator(".prep-tab").nth(2).click()
        assert area.input_value() == "A draft" and not saves
        page.locator(".slot-card").nth(1).click()
        page.locator(".slot-card").nth(0).click()
        assert area.input_value() == "A draft"
        switch = page.locator(".top-btn--ghost")
        page.once("dialog", lambda dialog: dialog.dismiss())
        switch.click()
        assert area.input_value() == "A draft"
        with page.expect_request("**/saveSpeech"):
            page.keyboard.press("Control+s")
        page.wait_for_function('document.querySelector(".top-btn--ghost").disabled')
        assert len(pending) == 1 and switch.is_disabled()
        pending[0][0].fulfill(json=pending[0][1])
        page.wait_for_function('!document.querySelector(".top-btn--ghost").disabled')
        switch.click()
        page.locator(".gate input").fill(b)
        page.locator(".gate-card__submit").click()
        area.wait_for()
        assert area.input_value() == "b-original"
        area.fill("B draft")
        with page.expect_response("**/saveSpeech"):
            page.keyboard.press("Control+s")
        assert [(r["token"], r["content_text"]) for r in saves] == [
            (a, "A draft"),
            (b, "B draft"),
        ]
        assert "token=" not in page.url
        assert not errors, errors
        print("通过：致辞保留、取消退出、保存互斥与空间隔离")
    finally:
        browser.close()

with sync_playwright() as p:
    browser = p.chromium.launch(headless=True)
    page = browser.new_page()
    page.set_default_timeout(4500)
    errors = []
    page.on("pageerror", lambda err: errors.append(str(err)))
    current = [1]
    writes = []

    def handle(route):
        r = route.request
        u = urlsplit(r.url)
        file = dist / u.path.removeprefix("/pc/").lstrip("/")
        if file.is_dir():
            file = file / "index.html"
        if file.is_file() and dist in file.resolve().parents:
            route.fulfill(path=file)
            return
        name = u.path.split("/")[-1]
        result = {}
        if name == "padSnapshot":
            result = dict(
                workspace=dict(id=42, groom_name="test"),
                order={},
                program=dict(version_no=current[0], current_live_scene_no=1),
                scenes_flat=[
                    dict(
                        scene_no=i,
                        title="Cue" + str(i),
                        act_code="act1",
                        audio_url="",
                        director_cue={},
                    )
                    for i in [1, 2, 3]
                ],
                materials={"lists": []},
                offline_audio_manifest=[],
                live_versions=dict(program_rev=1, timeline_rev=1, props_rev=1),
            )
        if name == "padAdvanceScene":
            writes.append(json.loads(r.post_data))
        if name == "padLiveState":
            result = dict(
                program_changed=True,
                execution_version=current[0],
                current_live_scene_no=2,
                program_rev=4,
                timeline_rev=1,
                props_rev=1,
            )
        route.fulfill(json={"code": 1, "data": result})

    page.route("**/*", handle)
    try:
        page.goto("http://localhost/pc/wedding-soundpad/?code=Ba21T002")
        page.locator(".topbar").wait_for()
        with page.expect_response("**/padAdvanceScene"):
            page.keyboard.press("ArrowRight")
        assert len(writes) == 1 and writes[0]["expected_version_no"] == 1
        current[0] = 2
        btn = page.get_by_text("执行版已变化", exact=False).first
        btn.wait_for(timeout=9700)
        page.keyboard.press("ArrowRight")
        page.get_by_text("执行版本已变化，请核对后刷新", exact=True).wait_for()
        assert len(writes) == 1
        page.once("dialog", lambda dialog: dialog.dismiss())
        btn.click()
        assert btn.is_visible()
        page.once("dialog", lambda dialog: dialog.accept())
        btn.click()
        btn.wait_for(state="hidden")
        with page.expect_response("**/padAdvanceScene"):
            page.keyboard.press("ArrowRight")
        assert len(writes) == 2 and writes[1]["expected_version_no"] == 2
        assert not errors, errors
        print("通过：识别换版、禁止旧版推进、取消刷新及切到新版")
    finally:
        browser.close()
