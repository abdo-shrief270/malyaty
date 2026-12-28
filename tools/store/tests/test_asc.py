import hashlib
import json

import pytest
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric import ec

import asc_listing
from asc_listing import AscClient, AscToken, review_detail_from_env, sync
from common import Log, Response, StoreError, load_listing
from helpers import FakeTransport, Lines, js, make_app, write_png


class StaticToken:
    def get(self):
        return "synthetic.jwt.token"


def client(t, out=None, dry_run=False):
    return AscClient(t, Log(out or Lines()), StaticToken(), dry_run, sleep=lambda s: None)


class Store:
    """A fake App Store Connect: an app with an editable app info, and (optionally) an editable version that already
    has its ar-SA localization and a screenshot set with one old screenshot."""

    def __init__(self, *, existing=True, versions=None, info_state="PREPARE_FOR_SUBMISSION", parts=1, fail_delivery=False):
        self.existing = existing
        self.versions = versions
        self.info_state = info_state
        self.parts = parts
        self.fail_delivery = fail_delivery
        self.polls = {}
        self.n = 0

    def __call__(self, call):
        p = call.path
        if not call.url.startswith("https://api.appstoreconnect.apple.com"):
            return Response(200, b"")
        if call.method == "GET":
            if p.startswith("/v1/apps?"):
                return js({"data": [{"id": "A1", "type": "apps", "attributes": {"bundleId": "test.example.demo"}}]})
            if p.startswith("/v1/apps/A1/appInfos"):
                return js(
                    {
                        "data": [
                            {"id": "INFO-LIVE", "attributes": {"state": "READY_FOR_DISTRIBUTION"}},
                            {"id": "INFO1", "attributes": {"state": self.info_state}},
                        ]
                    }
                )
            if p.startswith("/v1/appInfos/INFO1/appInfoLocalizations"):
                return js({"data": [{"id": "IL1", "attributes": {"locale": "ar-SA"}}] if self.existing else []})
            if p == "/v1/appInfos/INFO1/ageRatingDeclaration":
                return js({"data": {"id": "AR1", "type": "ageRatingDeclarations"}})
            if p.startswith("/v1/apps/A1/appStoreVersions"):
                versions = self.versions
                if versions is None:
                    versions = [
                        {"id": "V0", "attributes": {"versionString": "1.0.0", "appVersionState": "READY_FOR_DISTRIBUTION"}},
                        {"id": "V1", "attributes": {"versionString": "1.2.3", "appVersionState": "PREPARE_FOR_SUBMISSION"}},
                    ]
                return js({"data": versions})
            if "/appStoreVersionLocalizations?" in p:
                return js({"data": [{"id": "VL1"}] if self.existing else []})
            if p.endswith("/appStoreReviewDetail"):
                return js({"data": {"id": "RD1"}}) if self.existing else js({"errors": [{"status": "404"}]}, 404)
            if "/appScreenshotSets?" in p:
                return js({"data": [{"id": "SET1"}] if self.existing else []})
            if p.startswith("/v1/appScreenshotSets/SET1/appScreenshots"):
                return js({"data": [{"id": "OLD1"}] if self.existing else []})
            if p.startswith("/v1/appScreenshots/"):
                sid = p.split("/")[3].split("?")[0]
                self.polls[sid] = self.polls.get(sid, 0) + 1
                state = "FAILED" if self.fail_delivery else ("COMPLETE" if self.polls[sid] >= 2 else "UPLOAD_COMPLETE")
                errors = [{"code": "IMAGE_INCORRECT_DIMENSIONS", "description": "Wrong size"}] if self.fail_delivery else []
                return js({"data": {"id": sid, "attributes": {"assetDeliveryState": {"state": state, "errors": errors}}}})
            return js({"data": []})
        if call.method == "POST":
            self.n += 1
            body = call.json()["data"]
            type_ = body["type"]
            attrs = {}
            if type_ == "appScreenshots":
                size = body["attributes"]["fileSize"]
                half = size // 2 if self.parts == 2 else size
                attrs["uploadOperations"] = [
                    {
                        "method": "PUT",
                        "url": f"https://store.example.test/upload/{self.n}/a?sig=SIGNATURE",
                        "offset": 0,
                        "length": half,
                        "requestHeaders": [{"name": "Content-Type", "value": "image/png"}],
                    }
                ]
                if self.parts == 2:
                    attrs["uploadOperations"].append(
                        {
                            "method": "PUT",
                            "url": f"https://store.example.test/upload/{self.n}/b",
                            "offset": half,
                            "length": size - half,
                            "requestHeaders": [],
                        }
                    )
                ids = {"appStoreVersions": "V-NEW", "appScreenshotSets": "SET-NEW"}
                return js({"data": {"id": ids.get(type_, f"S{self.n}"), "type": type_, "attributes": attrs}}, 201)
            return js(
                {"data": {"id": {"appStoreVersions": "V-NEW", "appScreenshotSets": "SET-NEW"}.get(type_, f"N{self.n}"), "type": type_}}, 201
            )
        return Response(204 if call.method == "DELETE" else 200, b"")


def app_listing(tmp_path, iphone=2, ipad=0):
    store = make_app(tmp_path)
    for i in range(iphone):
        write_png(store / "app-store" / f"iphone-69-{i + 1}.png", 1320, 2868)
    for i in range(ipad):
        write_png(store / "app-store" / f"ipad-13-{i + 1}.png", 2064, 2752)
    return load_listing("mobile", root=tmp_path)


REVIEW = {
    "contactFirstName": "Test",
    "contactLastName": "Reviewer",
    "contactPhone": "+201000000000",
    "contactEmail": "review@example.test",
    "demoAccountName": "demo-user",
    "demoAccountPassword": "Synthetic-Pass-42",
    "demoAccountRequired": True,
}


def test_call_sequence_for_an_existing_listing(tmp_path):
    listing = app_listing(tmp_path, iphone=2)
    t = FakeTransport(route=Store())
    out = Lines()
    sync(listing, client(t, out), review=REVIEW, whats_new={"ar-SA": "إصلاحات"})
    api = [str(c) for c in t.calls if c.url.startswith("https://api.appstoreconnect.apple.com")]
    assert api == [
        "GET /v1/apps?filter[bundleId]=test.example.demo&limit=10",
        "GET /v1/apps/A1/appInfos?limit=20",
        "PATCH /v1/appInfos/INFO1",
        "GET /v1/appInfos/INFO1/appInfoLocalizations?filter[locale]=ar-SA",
        "PATCH /v1/appInfoLocalizations/IL1",
        "GET /v1/appInfos/INFO1/ageRatingDeclaration",
        "PATCH /v1/ageRatingDeclarations/AR1",
        "GET /v1/apps/A1/appStoreVersions?filter[platform]=IOS&limit=50",
        "GET /v1/appStoreVersions/V1/appStoreVersionLocalizations?filter[locale]=ar-SA",
        "PATCH /v1/appStoreVersionLocalizations/VL1",
        "GET /v1/appStoreVersions/V1/appStoreReviewDetail",
        "PATCH /v1/appStoreReviewDetails/RD1",
        "GET /v1/appStoreVersionLocalizations/VL1/appScreenshotSets?filter[screenshotDisplayType]=APP_IPHONE_67",
        "GET /v1/appScreenshotSets/SET1/appScreenshots?limit=50",
        "DELETE /v1/appScreenshots/OLD1",
        "POST /v1/appScreenshots",
        "PATCH /v1/appScreenshots/S1",
        "GET /v1/appScreenshots/S1",
        "GET /v1/appScreenshots/S1",
        "POST /v1/appScreenshots",
        "PATCH /v1/appScreenshots/S2",
        "GET /v1/appScreenshots/S2",
        "GET /v1/appScreenshots/S2",
        "PATCH /v1/appScreenshotSets/SET1/relationships/appScreenshots",
    ]
    by = {str(c): c for c in t.calls}
    assert by["PATCH /v1/appInfos/INFO1"].json()["data"]["relationships"]["primaryCategory"] == {
        "data": {"type": "appCategories", "id": "BUSINESS"}
    }
    assert by["PATCH /v1/appInfoLocalizations/IL1"].json()["data"]["attributes"] == {
        "name": "Demo",
        "privacyPolicyUrl": "https://example.test/privacy",
        "subtitle": "عنوان فرعي",
    }
    age = by["PATCH /v1/ageRatingDeclarations/AR1"].json()["data"]["attributes"]
    assert age["violenceRealistic"] == "NONE" and age["messagingAndChat"] is False
    vl = by["PATCH /v1/appStoreVersionLocalizations/VL1"].json()["data"]["attributes"]
    assert vl == {
        "description": "وصف تجريبي للتطبيق.",
        "supportUrl": "https://example.test/support",
        "keywords": "تجربة,اختبار",
        "promotionalText": "نص ترويجي تجريبي.",
        "marketingUrl": "https://example.test",
        "whatsNew": "إصلاحات",
    }
    assert by["PATCH /v1/appStoreReviewDetails/RD1"].json()["data"]["attributes"] == REVIEW
    order = by["PATCH /v1/appScreenshotSets/SET1/relationships/appScreenshots"].json()
    assert order == {"data": [{"type": "appScreenshots", "id": "S1"}, {"type": "appScreenshots", "id": "S2"}]}
    # The iPad group has no files yet: skipped with a warning, nothing sent for it.
    assert "APP_IPAD_PRO_3GEN_129" in out.text
    assert not any("APP_IPAD" in c.url for c in t.calls)


def test_every_locale_gets_its_texts_and_screenshots(tmp_path):
    store = make_app(tmp_path, english=True)
    write_png(store / "app-store" / "iphone-69-1.png", 1320, 2868)
    write_png(store / "app-store" / "en-iphone-69-1.png", 1320, 2868)
    listing = load_listing("mobile", root=tmp_path)

    class TwoLocales(Store):
        """Each locale has its own version localization (VL-<locale>) and no screenshot set yet."""

        def __call__(self, call):
            if call.method == "GET" and "/appStoreVersionLocalizations?" in call.path:
                return js({"data": [{"id": "VL-" + call.path.rsplit("=", 1)[1]}]})
            if call.method == "GET" and "/appScreenshotSets?" in call.path:
                return js({"data": []})
            return super().__call__(call)

    t = FakeTransport(route=TwoLocales())
    sync(listing, client(t), whats_new={"en-US": "Fixes"})
    calls = [str(c) for c in t.calls]
    assert "GET /v1/appInfos/INFO1/appInfoLocalizations?filter[locale]=ar-SA" in calls
    assert "GET /v1/appInfos/INFO1/appInfoLocalizations?filter[locale]=en-US" in calls
    by = {str(c): c for c in t.calls}
    ar = by["PATCH /v1/appStoreVersionLocalizations/VL-ar-SA"].json()["data"]["attributes"]
    en = by["PATCH /v1/appStoreVersionLocalizations/VL-en-US"].json()["data"]["attributes"]
    assert ar["description"] == "وصف تجريبي للتطبيق." and "whatsNew" not in ar
    assert en == {
        "description": "A demo description.",
        "supportUrl": "https://example.test/en/support",
        "keywords": "demo,test",
        "whatsNew": "Fixes",
    }
    # Each locale's screenshots go to a set under that locale's own version localization.
    sets = [
        c.json()["data"]["relationships"]["appStoreVersionLocalization"]["data"]["id"]
        for c in t.calls
        if str(c) == "POST /v1/appScreenshotSets"
    ]
    assert sets == ["VL-ar-SA", "VL-en-US"]
    names = [c.json()["data"]["attributes"]["fileName"] for c in t.calls if str(c) == "POST /v1/appScreenshots"]
    assert names == ["iphone-69-1.png", "en-iphone-69-1.png"]


def test_print_localizations_sends_nothing(capsys):
    assert asc_listing.main(["--print-localizations", "--whats-new", "en-US=Bug fixes"], env={}) == 0
    out = json.loads(capsys.readouterr().out)
    assert [item["locale"] for item in out] == ["ar-SA", "en-US"]
    assert out[1]["whats_new"] == "Bug fixes" and "whats_new" not in out[0]
    assert all(item["description"] and item["support_url"].startswith("https://") for item in out)


def test_creates_what_is_missing(tmp_path):
    listing = app_listing(tmp_path, iphone=1, ipad=1)
    t = FakeTransport(route=Store(existing=False, versions=[]))
    out = Lines()
    sync(listing, client(t, out), whats_new={"ar-SA": "ignored on the first version"})
    posts = [(c.path, c.json()["data"]) for c in t.calls if c.method == "POST"]
    paths = [p for p, _ in posts]
    assert paths == [
        "/v1/appInfoLocalizations",
        "/v1/appStoreVersions",
        "/v1/appStoreVersionLocalizations",
        "/v1/appScreenshotSets",
        "/v1/appScreenshots",
        "/v1/appScreenshotSets",
        "/v1/appScreenshots",
    ]
    data = dict(posts[:3])
    assert data["/v1/appInfoLocalizations"]["attributes"]["locale"] == "ar-SA"
    assert data["/v1/appInfoLocalizations"]["relationships"] == {"appInfo": {"data": {"type": "appInfos", "id": "INFO1"}}}
    assert data["/v1/appStoreVersions"]["attributes"] == {"platform": "IOS", "versionString": "1.2.3"}
    assert data["/v1/appStoreVersions"]["relationships"] == {"app": {"data": {"type": "apps", "id": "A1"}}}
    vl = data["/v1/appStoreVersionLocalizations"]
    assert "whatsNew" not in vl["attributes"] and vl["attributes"]["locale"] == "ar-SA"
    assert vl["relationships"] == {"appStoreVersion": {"data": {"type": "appStoreVersions", "id": "V-NEW"}}}
    sets = [d["attributes"]["screenshotDisplayType"] for p, d in posts if p == "/v1/appScreenshotSets"]
    assert sets == ["APP_IPHONE_67", "APP_IPAD_PRO_3GEN_129"]
    assert "first App Store version" in out.text
    assert "STORE_REVIEW_" in out.text  # review detail skipped with a warning
    assert not any("appStoreReviewDetail" in c.url for c in t.calls)


def test_screenshot_upload_operations(tmp_path):
    listing = app_listing(tmp_path, iphone=1)
    t = FakeTransport(route=Store(parts=2))
    out = Lines()
    sync(listing, client(t, out), only="images")
    data = (listing.base / "app-store" / "iphone-69-1.png").read_bytes()
    reserve = next(c for c in t.calls if str(c) == "POST /v1/appScreenshots")
    assert reserve.json()["data"]["attributes"] == {"fileName": "iphone-69-1.png", "fileSize": len(data)}
    assert reserve.json()["data"]["relationships"] == {"appScreenshotSet": {"data": {"type": "appScreenshotSets", "id": "SET1"}}}
    puts = [c for c in t.calls if c.url.startswith("https://store.example.test")]
    assert [c.method for c in puts] == ["PUT", "PUT"]
    assert puts[0].body + puts[1].body == data
    assert puts[0].headers == {"Content-Type": "image/png"}
    assert "Authorization" not in puts[1].headers  # our token never goes to the storage host
    commit = next(c for c in t.calls if c.method == "PATCH" and c.path.startswith("/v1/appScreenshots/"))
    assert commit.json()["data"]["attributes"] == {"uploaded": True, "sourceFileChecksum": hashlib.md5(data).hexdigest()}
    # Only screenshots: no app info, age rating or localization text changes.
    assert not any(
        c.method == "PATCH" and ("appInfo" in c.path or "ageRating" in c.path or "VersionLocalizations" in c.path) for c in t.calls
    )
    assert "SIGNATURE" not in out.text  # signed upload URLs are not printed


def test_failed_processing_stops(tmp_path):
    listing = app_listing(tmp_path, iphone=1)
    t = FakeTransport(route=Store(fail_delivery=True))
    with pytest.raises(StoreError, match="Wrong size"):
        sync(listing, client(t), only="images")


def test_no_app_record(tmp_path):
    listing = app_listing(tmp_path)
    t = FakeTransport(route=lambda c: js({"data": []}))
    with pytest.raises(StoreError, match="create the app record first"):
        sync(listing, client(t))


def test_app_info_not_editable_is_a_warning(tmp_path):
    listing = app_listing(tmp_path, iphone=0)
    t = FakeTransport(route=Store(info_state="WAITING_FOR_REVIEW"))
    out = Lines()
    sync(listing, client(t, out), only="texts")
    assert not any("/v1/appInfos/INFO1" in c.path for c in t.calls)
    assert "no app info is being prepared" in out.text


def test_api_errors_are_readable(tmp_path):
    listing = app_listing(tmp_path)

    def route(call):
        if call.path.startswith("/v1/apps?"):
            return js({"errors": [{"title": "Forbidden", "detail": "The API key lacks the App Manager role."}]}, 403)
        return None

    with pytest.raises(StoreError, match="HTTP 403: Forbidden: The API key lacks the App Manager role"):
        sync(listing, client(FakeTransport(route=route)))


def test_review_detail_from_env():
    assert review_detail_from_env({}) is None
    assert review_detail_from_env({"STORE_REVIEW_NOTES": "  "}) is None
    got = review_detail_from_env({"STORE_REVIEW_CONTACT_FIRST_NAME": "Test", "STORE_REVIEW_DEMO_LOGIN": "demo"})
    assert got == {"contactFirstName": "Test", "demoAccountName": "demo", "demoAccountRequired": True}


def test_dry_run_prints_plan_and_no_secrets(monkeypatch, capsys):
    env = {
        "STORE_REVIEW_CONTACT_FIRST_NAME": "Synthfirst",
        "STORE_REVIEW_CONTACT_LAST_NAME": "Synthlast",
        "STORE_REVIEW_CONTACT_PHONE": "+201011112222",
        "STORE_REVIEW_CONTACT_EMAIL": "reviewer@example.test",
        "STORE_REVIEW_DEMO_LOGIN": "demo-login-777",
        "STORE_REVIEW_DEMO_PASSWORD": "Demo-Secret-Password-9",
        "STORE_REVIEW_NOTES": "Activation code 123456 for the reviewer",
        "APP_STORE_CONNECT_KEY_P8": "-----BEGIN PRIVATE KEY-----\nSYNTHETICKEYMATERIAL0123456789\n-----END PRIVATE KEY-----",
    }
    assert asc_listing.main(["--app", "mobile", "--dry-run"], env=env) == 0
    captured = capsys.readouterr()
    text = captured.out + captured.err
    assert "[dry-run] PATCH /v1/ageRatingDeclarations/AGERATING" in text
    assert "[dry-run] POST /v1/appStoreReviewDetails" in text
    for value in env.values():
        assert value not in text
    assert "SYNTHETICKEYMATERIAL" not in text


def test_missing_credentials(capsys):
    assert asc_listing.main(["--app", "mobile"], env={}) == 1
    assert "APP_STORE_CONNECT_KEY_ID" in capsys.readouterr().err


def test_token_is_es256_with_key_id():
    import jwt

    key = ec.generate_private_key(ec.SECP256R1())
    pem = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()).decode()
    token = AscToken("KEYID12345", "00000000-0000-0000-0000-000000000000", pem).get()
    assert jwt.get_unverified_header(token) == {"alg": "ES256", "kid": "KEYID12345", "typ": "JWT"}
    claims = jwt.decode(token, key.public_key(), algorithms=["ES256"], audience="appstoreconnect-v1")
    assert claims["exp"] - claims["iat"] <= 1200
    with pytest.raises(StoreError, match=r"not a valid \.p8"):
        AscToken("K", "I", "not a key").get()


def test_content_rights_declaration(tmp_path):
    make_app(tmp_path, listing={"app_store": {"content_rights_declaration": "DOES_NOT_USE_THIRD_PARTY_CONTENT"}})
    listing = load_listing("mobile", root=tmp_path)
    t = FakeTransport(route=Store())
    sync(listing, client(t), only="texts")
    patch = next(c for c in t.calls if str(c) == "PATCH /v1/apps/A1")
    assert patch.json()["data"]["attributes"] == {"contentRightsDeclaration": "DOES_NOT_USE_THIRD_PARTY_CONTENT"}
    assert str(t.calls[1]) == "PATCH /v1/apps/A1"  # right after the app lookup
    make_app(tmp_path, listing={"app_store": {"content_rights_declaration": "MAYBE"}})
    with pytest.raises(StoreError, match="content_rights_declaration"):
        load_listing("mobile", root=tmp_path)


def test_copyright_is_set_on_the_version_with_the_current_year(tmp_path):
    import datetime

    make_app(tmp_path, listing={"app_store": {"copyright": "{year} Example"}})
    listing = load_listing("mobile", root=tmp_path)
    t = FakeTransport(route=Store())
    sync(listing, client(t), only="texts")
    patch = next(c for c in t.calls if str(c) == "PATCH /v1/appStoreVersions/V1")
    assert patch.json()["data"]["attributes"] == {"copyright": f"{datetime.date.today().year} Example"}
    # Screenshots only: the version's texts, copyright included, are left alone.
    t = FakeTransport(route=Store())
    sync(listing, client(t), only="images")
    assert not any(str(c) == "PATCH /v1/appStoreVersions/V1" for c in t.calls)


def test_a_submission_needs_every_review_value_and_a_valid_phone():
    full = {
        "STORE_REVIEW_CONTACT_FIRST_NAME": "Test",
        "STORE_REVIEW_CONTACT_LAST_NAME": "Reviewer",
        "STORE_REVIEW_CONTACT_PHONE": "+20  10 0000 0000",
        "STORE_REVIEW_CONTACT_EMAIL": "review@example.test",
        "STORE_REVIEW_DEMO_LOGIN": "demo@example.test",
        "STORE_REVIEW_DEMO_PASSWORD": "synthetic-password",
    }
    got = review_detail_from_env(full, require=True)
    assert got is not None and got["contactPhone"] == "+20 10 0000 0000" and got["demoAccountRequired"] is True
    with pytest.raises(StoreError, match="STORE_REVIEW_CONTACT_EMAIL, STORE_REVIEW_DEMO_PASSWORD"):
        review_detail_from_env(
            {k: v for k, v in full.items() if k not in ("STORE_REVIEW_CONTACT_EMAIL", "STORE_REVIEW_DEMO_PASSWORD")}, require=True
        )
    with pytest.raises(StoreError, match="must start with \\+"):
        review_detail_from_env({**full, "STORE_REVIEW_CONTACT_PHONE": "01000000000"})
    with pytest.raises(StoreError, match="not an email"):
        review_detail_from_env({**full, "STORE_REVIEW_CONTACT_EMAIL": "review"})


def test_screenshots_already_uploaded_are_not_sent_again(tmp_path):
    listing = app_listing(tmp_path, iphone=2)
    files = sorted((listing.base / "app-store").glob("iphone-69-*.png"))
    sums = [hashlib.md5(f.read_bytes()).hexdigest() for f in files]

    class Same(Store):
        def __call__(self, call):
            if call.method == "GET" and call.path.startswith("/v1/appScreenshotSets/SET1/appScreenshots"):
                return js({"data": [{"id": f"OLD{i}", "attributes": {"sourceFileChecksum": s}} for i, s in enumerate(sums)]})
            return super().__call__(call)

    t = FakeTransport(route=Same())
    sync(listing, client(t), only="images")
    assert not any(c.method in ("POST", "DELETE") and "appScreenshot" in c.url for c in t.calls)
