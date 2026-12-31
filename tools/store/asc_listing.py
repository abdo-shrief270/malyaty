#!/usr/bin/env python3
"""Push the app's App Store listing from the repo (``apps/mobile/store/listing.json``) through the App Store Connect API.

What it sets, in order: the content-rights declaration; the app info being prepared (primary category; each
locale's name, subtitle and privacy policy URL; the age-rating declaration); the editable App Store version (created
for pubspec's version when there is none) and each of its locales (description, keywords, promotional text, support
and marketing URLs, optional what's new); App Review information (from STORE_REVIEW_* secrets, skipped when absent);
and each locale's screenshots per display size.

    python tools/store/asc_listing.py --app mobile --dry-run
    python tools/store/asc_listing.py --app mobile --only images
    python tools/store/asc_listing.py --app mobile --whats-new ar-SA="إصلاحات" --whats-new en-US="Bug fixes"
    python tools/store/asc_listing.py --app mobile --print-localizations   # for the release workflow, sends nothing

Environment: APP_STORE_CONNECT_KEY_ID, APP_STORE_CONNECT_ISSUER_ID, APP_STORE_CONNECT_KEY_P8 (unless --dry-run);
optional STORE_REVIEW_CONTACT_FIRST_NAME, STORE_REVIEW_CONTACT_LAST_NAME, STORE_REVIEW_CONTACT_PHONE,
STORE_REVIEW_CONTACT_EMAIL, STORE_REVIEW_DEMO_LOGIN, STORE_REVIEW_DEMO_PASSWORD, STORE_REVIEW_NOTES.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import time
import urllib.parse
from collections.abc import Callable
from pathlib import Path
from typing import Any

from common import (
    APPS,
    ASC_SCREENSHOTS_MAX,
    ASC_WHATS_NEW_MAX,
    AscLocale,
    Listing,
    Log,
    Response,
    StoreError,
    Transport,
    body_fields,
    check_asc_screenshot,
    exit_on_error,
    load_listing,
    parse_whats_new,
    resolve_groups,
    url_host,
    url_path,
    version_localizations,
)

API = "https://api.appstoreconnect.apple.com"

# appInfos.state values whose app info can still be edited.
EDITABLE_INFO_STATES = ("PREPARE_FOR_SUBMISSION", "DEVELOPER_REJECTED", "REJECTED", "READY_FOR_REVIEW")
# appStoreVersions.appVersionState (and the older appStoreState) values whose version can still be edited.
EDITABLE_VERSION_STATES = (
    "PREPARE_FOR_SUBMISSION",
    "DEVELOPER_REJECTED",
    "REJECTED",
    "METADATA_REJECTED",
    "INVALID_BINARY",
    "READY_FOR_REVIEW",
)

REVIEW_ENV = {
    "contactFirstName": "STORE_REVIEW_CONTACT_FIRST_NAME",
    "contactLastName": "STORE_REVIEW_CONTACT_LAST_NAME",
    "contactPhone": "STORE_REVIEW_CONTACT_PHONE",
    "contactEmail": "STORE_REVIEW_CONTACT_EMAIL",
    "demoAccountName": "STORE_REVIEW_DEMO_LOGIN",
    "demoAccountPassword": "STORE_REVIEW_DEMO_PASSWORD",
    "notes": "STORE_REVIEW_NOTES",
}


class AscToken:
    """ES256 JSON Web Token for the App Store Connect API (valid at most 20 minutes; renewed after 10)."""

    def __init__(self, key_id: str, issuer_id: str, private_key: str) -> None:
        self._key_id, self._issuer, self._key = key_id, issuer_id, private_key
        self._token: str | None = None
        self._made = 0.0

    def get(self) -> str:
        if self._token and time.time() - self._made < 600:
            return self._token
        import jwt  # PyJWT[crypto]

        now = int(time.time())
        try:
            self._token = jwt.encode(
                {"iss": self._issuer, "iat": now, "exp": now + 1200, "aud": "appstoreconnect-v1"},
                self._key,
                algorithm="ES256",
                headers={"kid": self._key_id, "typ": "JWT"},
            )
        except (ValueError, TypeError) as e:
            raise StoreError("APP_STORE_CONNECT_KEY_P8 is not a valid .p8 private key") from e
        self._made = time.time()
        return self._token


class AscApiError(StoreError):
    def __init__(self, method: str, path: str, resp: Response) -> None:
        try:
            errs = resp.json()["errors"]
            message = "; ".join(f"{e.get('title', '')}: {e.get('detail', '')}".strip(": ") for e in errs)
        except (ValueError, KeyError, TypeError):
            message = resp.body[:300].decode("utf-8", "replace")
        self.status = resp.status
        super().__init__(f"App Store Connect API {method} {path}: HTTP {resp.status}: {message}")


class AscClient:
    def __init__(self, transport: Transport, log: Log, token: AscToken | None, dry_run: bool, sleep: Callable[[float], None] = time.sleep):
        self.transport = transport
        self.log = log
        self.token = token
        self.dry_run = dry_run
        self.sleep = sleep

    def _prefix(self) -> str:
        return "[dry-run] " if self.dry_run else ""

    def call(
        self, method: str, path: str, payload: Any = None, *, query: dict[str, str] | None = None, note: str = "", quiet: bool = False
    ) -> Any:
        url = API + path + ("?" + urllib.parse.urlencode(query) if query else "")
        if not quiet:
            detail = note or body_fields(payload)
            self.log.info(f"{self._prefix()}{method} {url_path(url)}{'  (' + detail + ')' if detail else ''}")
        headers = {"Accept": "application/json"}
        body = None
        if payload is not None:
            body = json.dumps(payload, ensure_ascii=False).encode()
            headers["Content-Type"] = "application/json"
        if self.token is not None:
            headers["Authorization"] = f"Bearer {self.token.get()}"
        resp = self.transport.request(method, url, headers=headers, body=body)
        if resp.status == 404 and method == "GET" and query is None and path.endswith("/appStoreReviewDetail"):
            return {"data": None}
        if resp.status >= 400:
            raise AscApiError(method, url_path(url), resp)
        return resp.json() if resp.body else {}

    def upload_part(self, op: dict[str, Any], chunk: bytes) -> None:
        """One of an asset's uploadOperations: the bytes go straight to Apple's storage with the headers it gave,
        never with our token."""
        url = op["url"]
        method = op.get("method", "PUT")
        self.log.info(f"{self._prefix()}{method} {url_host(url)} (part at {op.get('offset', 0)}, {len(chunk)} bytes)")
        headers = {h["name"]: h["value"] for h in op.get("requestHeaders") or []}
        resp = self.transport.request(method, url, headers=headers, body=chunk)
        if resp.status >= 400:
            raise StoreError(f"screenshot upload to {url_host(url)} failed: HTTP {resp.status}")


def _rel(type_: str, id_: str) -> dict[str, Any]:
    return {"data": {"type": type_, "id": id_}}


def _first(resp: Any) -> dict[str, Any] | None:
    data = (resp or {}).get("data")
    if isinstance(data, list):
        return data[0] if data else None
    return data or None


def _upsert(client: AscClient, existing: dict[str, Any] | None, type_: str, attrs: dict[str, Any], rels: dict[str, Any]) -> dict[str, Any]:
    if existing:
        resp = client.call("PATCH", f"/v1/{type_}/{existing['id']}", {"data": {"type": type_, "id": existing["id"], "attributes": attrs}})
    else:
        resp = client.call("POST", f"/v1/{type_}", {"data": {"type": type_, "attributes": attrs, "relationships": rels}})
    return _first(resp) or existing or {"id": "?"}


# What App Review needs before a version can be submitted (Apple refuses the submission otherwise).
REVIEW_REQUIRED = ("contactFirstName", "contactLastName", "contactPhone", "contactEmail", "demoAccountName", "demoAccountPassword")


def review_detail_from_env(env: dict[str, str], require: bool = False) -> dict[str, Any] | None:
    """App Review information from STORE_REVIEW_* values. With `require`, every value App Review needs must be set, so
    a submission fails here, in seconds, instead of at Apple after the build."""
    attrs: dict[str, Any] = {k: env[v].strip() for k, v in REVIEW_ENV.items() if env.get(v, "").strip()}
    if require:
        missing = [REVIEW_ENV[k] for k in REVIEW_REQUIRED if k not in attrs]
        if missing:
            raise StoreError(f"App Review needs these secrets before a submission: {', '.join(missing)}")
    if not attrs:
        return None
    phone = attrs.get("contactPhone")
    if phone is not None:
        phone = " ".join(phone.split())
        if not re.fullmatch(r"\+[0-9][0-9 ]{6,18}", phone):
            raise StoreError("STORE_REVIEW_CONTACT_PHONE must start with + and the country code, e.g. +20 10 xxxx xxxx")
        attrs["contactPhone"] = phone
    email = attrs.get("contactEmail")
    if email is not None and not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", email):
        raise StoreError("STORE_REVIEW_CONTACT_EMAIL is not an email address")
    if attrs.get("demoAccountName") or attrs.get("demoAccountPassword"):
        attrs["demoAccountRequired"] = True
    return attrs


def sync(
    listing: Listing,
    client: AscClient,
    *,
    only: str = "all",
    strict: bool = False,
    whats_new: dict[str, str] | None = None,
    review: dict[str, Any] | None = None,
    poll_seconds: float = 3.0,
    poll_tries: int = 40,
) -> None:
    asc, log = listing.asc, client.log
    whats_new = whats_new or {}
    shots: dict[str, dict[str, list[Path]]] = {}
    if only in ("all", "images"):
        for locale, loc in asc.locales.items():
            shots[locale] = resolve_groups(
                listing, loc.screenshots, check_asc_screenshot, f"App Store ({locale})", log, strict, ASC_SCREENSHOTS_MAX
            )

    apps = client.call("GET", "/v1/apps", query={"filter[bundleId]": asc.bundle_id, "limit": "10"})
    app = next((a for a in apps.get("data") or [] if a.get("attributes", {}).get("bundleId", asc.bundle_id) == asc.bundle_id), None)
    if not app:
        raise StoreError(f"no App Store Connect app with bundle ID {asc.bundle_id}: create the app record first (README)")
    app_id = app["id"]

    if only in ("all", "texts"):
        if asc.content_rights:
            client.call(
                "PATCH",
                f"/v1/apps/{app_id}",
                {"data": {"type": "apps", "id": app_id, "attributes": {"contentRightsDeclaration": asc.content_rights}}},
            )
        _sync_app_info(client, app_id, listing)

    version = _editable_version(client, app_id, listing)
    if only in ("all", "texts") and asc.copyright and version.get("attributes", {}).get("copyright") != asc.copyright:
        client.call(
            "PATCH",
            f"/v1/appStoreVersions/{version['id']}",
            {"data": {"type": "appStoreVersions", "id": version["id"], "attributes": {"copyright": asc.copyright}}},
        )
    vlocs = {
        locale: _sync_version_localization(client, version, loc, only, whats_new.get(locale, "")) for locale, loc in asc.locales.items()
    }

    if only in ("all", "texts"):
        if review:
            existing = _first(client.call("GET", f"/v1/appStoreVersions/{version['id']}/appStoreReviewDetail"))
            _upsert(client, existing, "appStoreReviewDetails", review, {"appStoreVersion": _rel("appStoreVersions", version["id"])})
        else:
            log.warn("no STORE_REVIEW_* values: App Review information is left as it is in App Store Connect")

    for locale, groups in shots.items():
        for display_type, files in groups.items():
            _sync_screenshots(client, vlocs[locale]["id"], display_type, files, poll_seconds, poll_tries)

    log.info("App Store listing " + ("checked (dry run, nothing sent)" if client.dry_run else "updated"))


def _sync_app_info(client: AscClient, app_id: str, listing: Listing) -> None:
    asc, log = listing.asc, client.log
    infos = client.call("GET", f"/v1/apps/{app_id}/appInfos", query={"limit": "20"}).get("data") or []
    info = next((i for i in infos if i.get("attributes", {}).get("state") in EDITABLE_INFO_STATES), None)
    if not info:
        log.warn(
            "no app info is being prepared (a version is in review or live with no new one started): category, name, "
            "subtitle, privacy policy URL and age rating were not changed"
        )
        return
    info_id = info["id"]
    client.call(
        "PATCH",
        f"/v1/appInfos/{info_id}",
        {"data": {"type": "appInfos", "id": info_id, "relationships": {"primaryCategory": _rel("appCategories", asc.primary_category)}}},
        note=f"primaryCategory {asc.primary_category}",
    )
    for loc in asc.locales.values():
        locs = client.call("GET", f"/v1/appInfos/{info_id}/appInfoLocalizations", query={"filter[locale]": loc.locale})
        attrs: dict[str, Any] = {"name": loc.name, "privacyPolicyUrl": loc.privacy_policy_url}
        if loc.subtitle:
            attrs["subtitle"] = loc.subtitle
        existing = _first(locs)
        if not existing:
            attrs["locale"] = loc.locale
        _upsert(client, existing, "appInfoLocalizations", attrs, {"appInfo": _rel("appInfos", info_id)})

    decl = _first(client.call("GET", f"/v1/appInfos/{info_id}/ageRatingDeclaration"))
    if not decl:
        raise StoreError("App Store Connect returned no age-rating declaration for the app info")
    client.call(
        "PATCH",
        f"/v1/ageRatingDeclarations/{decl['id']}",
        {"data": {"type": "ageRatingDeclarations", "id": decl["id"], "attributes": asc.age_rating}},
        note=f"{len(asc.age_rating)} answers",
    )


def _version_state(v: dict[str, Any]) -> str:
    a = v.get("attributes", {})
    return str(a.get("appVersionState") or a.get("appStoreState") or "")


def _editable_version(client: AscClient, app_id: str, listing: Listing) -> dict[str, Any]:
    versions = client.call("GET", f"/v1/apps/{app_id}/appStoreVersions", query={"filter[platform]": "IOS", "limit": "50"}).get("data") or []
    editable = next((v for v in versions if _version_state(v) in EDITABLE_VERSION_STATES), None)
    if editable:
        vs = editable.get("attributes", {}).get("versionString")
        if vs and vs != listing.version:
            client.log.warn(f"the version being prepared is {vs}, pubspec says {listing.version}; using {vs}")
        editable["_is_first"] = len(versions) == 1
        return editable
    created = _first(
        client.call(
            "POST",
            "/v1/appStoreVersions",
            {
                "data": {
                    "type": "appStoreVersions",
                    "attributes": {"platform": "IOS", "versionString": listing.version},
                    "relationships": {"app": _rel("apps", app_id)},
                }
            },
            note=f"platform, versionString {listing.version}",
        )
    )
    if not created:
        raise StoreError("App Store Connect created no version")
    created["_is_first"] = not versions
    return created


def _sync_version_localization(client: AscClient, version: dict[str, Any], asc: AscLocale, only: str, whats_new: str) -> dict[str, Any]:
    existing = _first(
        client.call("GET", f"/v1/appStoreVersions/{version['id']}/appStoreVersionLocalizations", query={"filter[locale]": asc.locale})
    )
    if only == "images" and existing:
        return existing
    attrs: dict[str, Any] = {"description": asc.description, "supportUrl": asc.support_url}
    if asc.keywords:
        attrs["keywords"] = asc.keywords
    if asc.promotional_text:
        attrs["promotionalText"] = asc.promotional_text
    if asc.marketing_url:
        attrs["marketingUrl"] = asc.marketing_url
    if whats_new.strip():
        if version.get("_is_first"):
            client.log.warn("what's new is ignored: this is the app's first App Store version, Apple doesn't accept it there")
        else:
            attrs["whatsNew"] = whats_new.strip()[:ASC_WHATS_NEW_MAX]
    if not existing:
        attrs["locale"] = asc.locale
    return _upsert(client, existing, "appStoreVersionLocalizations", attrs, {"appStoreVersion": _rel("appStoreVersions", version["id"])})


def _sync_screenshots(client: AscClient, vloc_id: str, display_type: str, files: list[Path], poll_seconds: float, poll_tries: int) -> None:
    sets = client.call(
        "GET", f"/v1/appStoreVersionLocalizations/{vloc_id}/appScreenshotSets", query={"filter[screenshotDisplayType]": display_type}
    )
    shot_set = _first(sets)
    if not shot_set:
        shot_set = _first(
            client.call(
                "POST",
                "/v1/appScreenshotSets",
                {
                    "data": {
                        "type": "appScreenshotSets",
                        "attributes": {"screenshotDisplayType": display_type},
                        "relationships": {"appStoreVersionLocalization": _rel("appStoreVersionLocalizations", vloc_id)},
                    }
                },
                note=f"screenshotDisplayType {display_type}",
            )
        )
        if not shot_set:
            raise StoreError(f"App Store Connect created no screenshot set for {display_type}")
    set_id = shot_set["id"]
    current = client.call("GET", f"/v1/appScreenshotSets/{set_id}/appScreenshots", query={"limit": "50"}).get("data") or []
    # The same files in the same order are already there: nothing to upload (a release re-runs this every time).
    wanted = [hashlib.md5(f.read_bytes()).hexdigest() for f in files]  # noqa: S324 (Apple's checksum is MD5)
    if current and [(c.get("attributes") or {}).get("sourceFileChecksum") for c in current] == wanted:
        client.log.info(f"{display_type}: the {len(files)} screenshots are already up to date")
        return
    for old in current:
        client.call("DELETE", f"/v1/appScreenshots/{old['id']}", note="remove the current screenshot")

    ids: list[str] = []
    for f in files:
        data = f.read_bytes()
        shot = _first(
            client.call(
                "POST",
                "/v1/appScreenshots",
                {
                    "data": {
                        "type": "appScreenshots",
                        "attributes": {"fileName": f.name, "fileSize": len(data)},
                        "relationships": {"appScreenshotSet": _rel("appScreenshotSets", set_id)},
                    }
                },
                note=f"{f.name}, {len(data)} bytes",
            )
        )
        if not shot:
            raise StoreError(f"App Store Connect reserved no screenshot for {f.name}")
        ops = shot.get("attributes", {}).get("uploadOperations") or []
        if not ops:
            raise StoreError(f"App Store Connect gave no upload operations for {f.name}")
        for op in ops:
            offset, length = int(op.get("offset", 0)), int(op.get("length", len(data)))
            client.upload_part(op, data[offset : offset + length])
        client.call(
            "PATCH",
            f"/v1/appScreenshots/{shot['id']}",
            {
                "data": {
                    "type": "appScreenshots",
                    "id": shot["id"],
                    "attributes": {"uploaded": True, "sourceFileChecksum": hashlib.md5(data).hexdigest()},  # noqa: S324 (Apple asks for MD5)
                }
            },
        )
        _wait_delivered(client, shot["id"], f.name, poll_seconds, poll_tries)
        ids.append(shot["id"])

    client.call(
        "PATCH",
        f"/v1/appScreenshotSets/{set_id}/relationships/appScreenshots",
        {"data": [{"type": "appScreenshots", "id": i} for i in ids]},
        note=f"order of {len(ids)} screenshots",
    )


def _wait_delivered(client: AscClient, shot_id: str, name: str, poll_seconds: float, poll_tries: int) -> None:
    for attempt in range(poll_tries):
        resp = client.call(
            "GET", f"/v1/appScreenshots/{shot_id}", query={"fields[appScreenshots]": "assetDeliveryState"}, quiet=attempt > 0
        )
        state = ((_first(resp) or {}).get("attributes", {}).get("assetDeliveryState") or {}).get("state")
        if state == "COMPLETE":
            return
        if state == "FAILED":
            errs = ((_first(resp) or {}).get("attributes", {}).get("assetDeliveryState") or {}).get("errors") or []
            detail = "; ".join(str(e.get("description") or e.get("code")) for e in errs)
            raise StoreError(f"App Store Connect could not process {name}: {detail or 'FAILED'}")
        client.sleep(poll_seconds)
    client.log.warn(f"{name} is still processing at App Store Connect; it usually finishes within minutes")


class DryRunTransport(Transport):
    """No network: answers like the API (an app with an app info being prepared, nothing else yet) so the whole plan
    is printed."""

    def __init__(self) -> None:
        self.n = 0

    def request(self, method: str, url: str, *, headers: dict[str, str] | None = None, body: bytes | None = None) -> Response:
        path = url_path(url)
        if not url.startswith(API):
            return Response(200, b"")
        if method == "GET" and path.startswith("/v1/apps?filter[bundleId]="):
            return _json({"data": [{"type": "apps", "id": "APP", "attributes": {}}]})
        if method == "GET" and path.split("?")[0].endswith("/appInfos"):
            return _json({"data": [{"type": "appInfos", "id": "APPINFO", "attributes": {"state": "PREPARE_FOR_SUBMISSION"}}]})
        if method == "GET" and path.endswith("/ageRatingDeclaration"):
            return _json({"data": {"type": "ageRatingDeclarations", "id": "AGERATING"}})
        if method == "GET" and "/v1/appScreenshots/" in path:
            return _json({"data": {"id": "x", "attributes": {"assetDeliveryState": {"state": "COMPLETE"}}}})
        if method == "GET":
            return _json({"data": []})
        if method == "POST":
            self.n += 1
            payload = json.loads(body or b"{}")
            type_ = payload.get("data", {}).get("type", "x")
            attrs: dict[str, Any] = {}
            if type_ == "appScreenshots":
                size = payload["data"]["attributes"]["fileSize"]
                attrs["uploadOperations"] = [
                    {"method": "PUT", "url": "https://upload.invalid/dry-run", "offset": 0, "length": size, "requestHeaders": []}
                ]
            return _json({"data": {"type": type_, "id": f"NEW-{type_}-{self.n}", "attributes": attrs}}, 201)
        return Response(204 if method == "DELETE" else 200, b"")


def _json(obj: Any, status: int = 200) -> Response:
    return Response(status, json.dumps(obj).encode())


def main(argv: list[str] | None = None, env: dict[str, str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--app", default="mobile", choices=list(APPS))
    parser.add_argument("--only", choices=["all", "texts", "images"], default="all")
    parser.add_argument("--dry-run", action="store_true", help="print the planned calls; no credentials, no network")
    parser.add_argument("--strict", action="store_true", help="fail when a screenshot group in listing.json has no files")
    parser.add_argument(
        "--whats-new",
        action="append",
        default=[],
        metavar="LOCALE=TEXT",
        help="what's new in this version for one locale (repeat per locale); ignored for the first version",
    )
    parser.add_argument(
        "--print-localizations",
        action="store_true",
        help="print the version texts of every locale as JSON for `app-store-connect publish` and stop; sends nothing",
    )
    parser.add_argument("--for-submission", action="store_true", help="before an App Store submission: every App Review value must be set")
    args = parser.parse_args(argv)
    env = dict(os.environ) if env is None else env
    log = Log()
    log.secret(*(env.get(v) for v in REVIEW_ENV.values()), env.get("APP_STORE_CONNECT_KEY_P8"))

    def run() -> int:
        listing = load_listing(args.app)
        whats_new = parse_whats_new(args.whats_new, listing.asc.locales)
        if args.print_localizations:
            print(json.dumps(version_localizations(listing, whats_new), ensure_ascii=False))
            return 0
        review = review_detail_from_env(env, require=args.for_submission)
        transport: Transport
        token = None
        if args.dry_run:
            transport = DryRunTransport()
        else:
            key_id, issuer, key = (
                env.get(k, "").strip() for k in ("APP_STORE_CONNECT_KEY_ID", "APP_STORE_CONNECT_ISSUER_ID", "APP_STORE_CONNECT_KEY_P8")
            )
            missing = [
                n
                for n, v in (
                    ("APP_STORE_CONNECT_KEY_ID", key_id),
                    ("APP_STORE_CONNECT_ISSUER_ID", issuer),
                    ("APP_STORE_CONNECT_KEY_P8", key),
                )
                if not v
            ]
            if missing:
                raise StoreError(f"not set: {', '.join(missing)} (or use --dry-run)")
            transport = Transport()
            token = AscToken(key_id, issuer, key)
        log.info(
            f"App Store: {listing.asc.bundle_id}, locales {', '.join(listing.asc.locales)}, only {args.only}, "
            f"review details {'from ' + ', '.join(sorted(review)) if review else 'not given'}"
        )
        client = AscClient(transport, log, token, args.dry_run)
        sync(listing, client, only=args.only, strict=args.strict, whats_new=whats_new, review=review)
        return 0

    return exit_on_error(run, log)


if __name__ == "__main__":
    sys.exit(main())
