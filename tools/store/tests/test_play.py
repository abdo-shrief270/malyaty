import json
import urllib.parse

import pytest
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric import rsa

import play_listing
from common import Log, Response, StoreError, load_listing
from helpers import FakeTransport, Lines, js, make_app, write_png
from play_listing import GoogleToken, PlayClient, sync


class StaticToken:
    def get(self):
        return "ya29.synthetic-access-token"


def app_with_images(tmp_path):
    store = make_app(tmp_path)
    write_png(store / "google-play" / "feature-graphic-1024x500.png", 1024, 500)
    write_png(store / "google-play" / "screenshot-2-b.png", 1080, 1920)
    write_png(store / "google-play" / "screenshot-1-a.png", 1080, 1920)
    return load_listing("mobile", root=tmp_path)


def route_edit(call):
    if call.method == "POST" and call.url.endswith("/edits"):
        return js({"id": "E1"})
    return None


def test_call_sequence(tmp_path):
    listing = app_with_images(tmp_path)
    t = FakeTransport(route=route_edit)
    out = Lines()
    sync(listing, PlayClient("test.example.demo", t, Log(out), StaticToken(), False), contact_email="support@example.test")

    base = "/androidpublisher/v3/applications/test.example.demo"
    up = "/upload/androidpublisher/v3/applications/test.example.demo"
    assert [str(c) for c in t.calls] == [
        f"POST {base}/edits",
        f"PUT {base}/edits/E1/listings/ar",
        f"DELETE {base}/edits/E1/listings/ar/featureGraphic",
        f"POST {up}/edits/E1/listings/ar/featureGraphic?uploadType=media",
        f"DELETE {base}/edits/E1/listings/ar/phoneScreenshots",
        f"POST {up}/edits/E1/listings/ar/phoneScreenshots?uploadType=media",
        f"POST {up}/edits/E1/listings/ar/phoneScreenshots?uploadType=media",
        f"PATCH {base}/edits/E1/details",
        f"POST {base}/edits/E1:commit",
    ]
    assert t.calls[1].json() == {
        "language": "ar",
        "title": "Demo",
        "shortDescription": "وصف قصير تجريبي",
        "fullDescription": "وصف تجريبي للتطبيق.",
    }
    # Screenshots go up in natural order, as PNG bytes, declared not AI-generated.
    shots = [c for c in t.calls if "phoneScreenshots?" in c.path]
    assert shots[0].body == (listing.base / "google-play" / "screenshot-1-a.png").read_bytes()
    assert shots[0].headers["Content-Type"] == "image/png"
    assert "aiGeneratedState=aiGeneratedStateNotAiGenerated" in shots[0].url
    assert t.calls[-2].json() == {"defaultLanguage": "ar", "contactWebsite": "https://example.test", "contactEmail": "support@example.test"}
    assert all(c.headers["Authorization"] == "Bearer ya29.synthetic-access-token" for c in t.calls)
    # The 10-inch group has no files: skipped with a warning, its images untouched.
    assert "tenInchScreenshots" in out.text
    assert not any("tenInchScreenshots" in c.path for c in t.calls)


def test_every_language_goes_into_one_edit(tmp_path):
    store = make_app(tmp_path, english=True)
    write_png(store / "google-play" / "screenshot-1-a.png", 1080, 1920)
    write_png(store / "google-play" / "en-screenshot-1-a.png", 1080, 1920)
    listing = load_listing("mobile", root=tmp_path)
    t = FakeTransport(route=route_edit)
    sync(listing, PlayClient("test.example.demo", t, Log(Lines()), StaticToken(), False), contact_email="support@example.test")

    base = "/androidpublisher/v3/applications/test.example.demo"
    up = "/upload/androidpublisher/v3/applications/test.example.demo"
    assert [str(c) for c in t.calls] == [
        f"POST {base}/edits",
        f"PUT {base}/edits/E1/listings/ar",
        f"DELETE {base}/edits/E1/listings/ar/phoneScreenshots",
        f"POST {up}/edits/E1/listings/ar/phoneScreenshots?uploadType=media",
        f"PUT {base}/edits/E1/listings/en-US",
        f"DELETE {base}/edits/E1/listings/en-US/phoneScreenshots",
        f"POST {up}/edits/E1/listings/en-US/phoneScreenshots?uploadType=media",
        f"PATCH {base}/edits/E1/details",
        f"POST {base}/edits/E1:commit",
    ]
    assert t.calls[4].json() == {
        "language": "en-US",
        "title": "Demo EN",
        "shortDescription": "A short demo description",
        "fullDescription": "A demo description.",
    }
    assert t.calls[6].body == (listing.base / "google-play" / "en-screenshot-1-a.png").read_bytes()
    assert t.calls[-2].json()["defaultLanguage"] == "ar"


def test_only_texts_and_only_images(tmp_path):
    listing = app_with_images(tmp_path)
    t = FakeTransport(route=route_edit)
    sync(listing, PlayClient("p", t, Log(Lines()), None, False), only="texts")
    assert [c.method for c in t.calls] == ["POST", "PUT", "PATCH", "POST"]
    t = FakeTransport(route=route_edit)
    sync(listing, PlayClient("p", t, Log(Lines()), None, False), only="images")
    assert not any(c.path.endswith("/listings/ar") or c.path.endswith("/details") for c in t.calls)
    assert t.calls[-1].path.endswith(":commit")


def test_failure_deletes_the_edit(tmp_path):
    listing = app_with_images(tmp_path)

    def route(call):
        if "featureGraphic" in call.url and call.method == "POST":
            return js({"error": {"code": 400, "message": "Image is invalid."}}, 400)
        return route_edit(call)

    t = FakeTransport(route=route)
    with pytest.raises(StoreError, match="Image is invalid"):
        sync(listing, PlayClient("p", t, Log(Lines()), None, False))
    assert str(t.calls[-1]) == "DELETE /androidpublisher/v3/applications/p/edits/E1"
    assert not any(c.path.endswith(":commit") for c in t.calls)


def test_rejected_update_needs_changes_not_sent_for_review(tmp_path):
    listing = app_with_images(tmp_path)
    message = "Changes cannot be sent for review automatically. Please set the query parameter changesNotSentForReview to true."

    def route(call):
        if call.path.endswith(":commit"):
            return js({"error": {"code": 400, "message": message}}, 400)
        return route_edit(call)

    t = FakeTransport(route=route)
    with pytest.raises(StoreError, match="Publishing overview"):
        sync(listing, PlayClient("p", t, Log(Lines()), None, False))
    assert t.calls[-1].method == "DELETE"

    t = FakeTransport(route=route_edit)
    sync(listing, PlayClient("p", t, Log(Lines()), None, False), changes_not_sent_for_review=True)
    assert t.calls[-1].path.endswith(":commit?changesNotSentForReview=true")


def test_strict_fails_before_any_request(tmp_path):
    listing = app_with_images(tmp_path)
    t = FakeTransport(route=route_edit)
    with pytest.raises(StoreError, match="tenInchScreenshots"):
        sync(listing, PlayClient("p", t, Log(Lines()), None, False), strict=True)
    assert t.calls == []


def test_dry_run_needs_no_credentials(monkeypatch, capsys):
    monkeypatch.delenv("PLAY_SERVICE_ACCOUNT_JSON", raising=False)
    assert play_listing.main(["--app", "mobile", "--dry-run"]) == 0
    out = capsys.readouterr().out
    assert "[dry-run] POST com.malyaty.app/edits" in out
    assert "[dry-run] PUT com.malyaty.app/edits/dry-run-edit/listings/ar" in out
    assert "[dry-run] PUT com.malyaty.app/edits/dry-run-edit/listings/en-US" in out
    assert out.strip().endswith("checked (dry run, nothing sent)")


def test_missing_key_is_an_error(monkeypatch, capsys):
    monkeypatch.delenv("PLAY_SERVICE_ACCOUNT_JSON", raising=False)
    assert play_listing.main(["--app", "mobile"]) == 1
    assert "PLAY_SERVICE_ACCOUNT_JSON is not set" in capsys.readouterr().err


def test_service_account_token_never_printed(tmp_path):
    key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
    pem = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()).decode()
    info = {
        "client_email": "uploader@example-project.iam.gserviceaccount.test",
        "private_key": pem,
        "token_uri": "https://oauth2.example.test/token",
    }
    listing = app_with_images(tmp_path)

    def route(call):
        if call.url == info["token_uri"]:
            form = urllib.parse.parse_qs(call.body.decode())
            assert form["grant_type"] == ["urn:ietf:params:oauth:grant-type:jwt-bearer"]
            import jwt

            claims = jwt.decode(form["assertion"][0], key.public_key(), algorithms=["RS256"], audience=info["token_uri"])
            assert claims["scope"] == "https://www.googleapis.com/auth/androidpublisher"
            return js({"access_token": "ya29.secret-token-value", "expires_in": 3600})
        return route_edit(call)

    t = FakeTransport(route=route)
    out = Lines()
    log = Log(out)
    sync(listing, PlayClient("p", t, log, GoogleToken(json.dumps(info), t, log), False))
    assert sum(1 for c in t.calls if c.url == info["token_uri"]) == 1  # cached
    assert t.calls[1].headers["Authorization"] == "Bearer ya29.secret-token-value"
    assert "ya29.secret-token-value" not in out.text
    assert "PRIVATE KEY" not in out.text


def test_bad_service_account_json():
    with pytest.raises(StoreError, match="not a service-account JSON key"):
        GoogleToken('{"type": "x"}', FakeTransport(), Log(Lines()))


def test_api_error_message_is_readable():
    err = play_listing.PlayApiError("POST", "p/edits", Response(403, b'{"error": {"message": "The caller does not have permission"}}'))
    assert "HTTP 403: The caller does not have permission" in str(err)
