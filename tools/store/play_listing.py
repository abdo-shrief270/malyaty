#!/usr/bin/env python3
"""Push the app's Google Play store listing from the repo (``apps/mobile/store/listing.json``) through the Google Play
Developer API (androidpublisher v3, edits).

One edit per run, for every listing language (the default language first): edits.insert → per language
listings.update (title, short and full description) and, per image type with files, images.deleteall then
images.upload in order → details.patch (website, email, default language) → edits.commit.
On any failure the edit is deleted, so nothing half-done reaches the listing.

    python tools/store/play_listing.py --app mobile --dry-run
    PLAY_SERVICE_ACCOUNT_JSON="$(cat key.json)" python tools/store/play_listing.py --app mobile --only texts

Environment: PLAY_SERVICE_ACCOUNT_JSON (the service account's JSON key, needed unless --dry-run), CONTACT_EMAIL
(optional, the listing's support email).
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import time
import urllib.parse
from pathlib import Path
from typing import Any

from common import (
    APPS,
    PLAY_IMAGE_TYPES,
    PLAY_SCREENSHOTS_MAX,
    Listing,
    Log,
    Response,
    StoreError,
    Transport,
    body_fields,
    check_play_image,
    exit_on_error,
    load_listing,
    resolve_groups,
    url_path,
)

API = "https://androidpublisher.googleapis.com/androidpublisher/v3/applications"
UPLOAD_API = "https://androidpublisher.googleapis.com/upload/androidpublisher/v3/applications"
SCOPE = "https://www.googleapis.com/auth/androidpublisher"


class GoogleToken:
    """OAuth access token for a service account (JWT bearer grant, RFC 7523), signed with the key from the JSON."""

    def __init__(self, service_account_json: str, transport: Transport, log: Log) -> None:
        try:
            info = json.loads(service_account_json)
            self._email = info["client_email"]
            self._key = info["private_key"]
            self._token_uri = info.get("token_uri") or "https://oauth2.googleapis.com/token"
        except (ValueError, KeyError) as e:
            raise StoreError("PLAY_SERVICE_ACCOUNT_JSON is not a service-account JSON key (client_email, private_key)") from e
        log.secret(self._key, info.get("private_key_id"))
        self._transport = transport
        self._log = log
        self._token: str | None = None
        self._expires = 0.0

    def get(self) -> str:
        if self._token and time.time() < self._expires - 60:
            return self._token
        import jwt  # PyJWT[crypto]

        now = int(time.time())
        assertion = jwt.encode(
            {"iss": self._email, "scope": SCOPE, "aud": self._token_uri, "iat": now, "exp": now + 3600},
            self._key,
            algorithm="RS256",
        )
        body = urllib.parse.urlencode({"grant_type": "urn:ietf:params:oauth:grant-type:jwt-bearer", "assertion": assertion})
        resp = self._transport.request(
            "POST", self._token_uri, headers={"Content-Type": "application/x-www-form-urlencoded"}, body=body.encode()
        )
        if resp.status != 200:
            raise StoreError(f"Google refused the service account's token request (HTTP {resp.status}); check PLAY_SERVICE_ACCOUNT_JSON")
        data = resp.json()
        self._token = str(data["access_token"])
        self._log.secret(self._token)
        self._expires = time.time() + int(data.get("expires_in", 3600))
        return self._token


class PlayClient:
    def __init__(self, package: str, transport: Transport, log: Log, token: GoogleToken | None, dry_run: bool) -> None:
        self.package = package
        self.transport = transport
        self.log = log
        self.token = token
        self.dry_run = dry_run

    def call(
        self,
        method: str,
        path: str,
        *,
        payload: Any = None,
        data: bytes | None = None,
        content_type: str = "application/json",
        upload: bool = False,
        query: dict[str, str] | None = None,
        note: str = "",
    ) -> Any:
        url = f"{UPLOAD_API if upload else API}/{self.package}{path}"
        if query:
            url += "?" + urllib.parse.urlencode(query)
        shown = url_path(url).split("/applications/", 1)[-1]
        detail = note or body_fields(payload)
        self.log.info(f"{'[dry-run] ' if self.dry_run else ''}{method} {shown}{'  (' + detail + ')' if detail else ''}")
        headers = {"Accept": "application/json"}
        body = data
        if payload is not None:
            body = json.dumps(payload, ensure_ascii=False).encode()
        if body is not None:
            headers["Content-Type"] = content_type
        if self.token is not None:
            headers["Authorization"] = f"Bearer {self.token.get()}"
        resp = self.transport.request(method, url, headers=headers, body=body)
        if resp.status >= 400:
            raise PlayApiError(method, shown, resp)
        return resp.json() if resp.body else {}


class PlayApiError(StoreError):
    def __init__(self, method: str, path: str, resp: Response) -> None:
        try:
            message = resp.json()["error"]["message"]
        except (ValueError, KeyError, TypeError):
            message = resp.body[:300].decode("utf-8", "replace")
        self.status = resp.status
        self.api_message = str(message)
        super().__init__(f"Google Play API {method} {path}: HTTP {resp.status}: {message}")


NOT_SENT_FOR_REVIEW_HINT = (
    "Google Play will not send these changes for review automatically (the app has a rejected update or changes "
    "already waiting). Run again with changes_not_sent_for_review (--changes-not-sent-for-review), then send the "
    "changes for review from Play Console → Publishing overview."
)


def sync(
    listing: Listing,
    client: PlayClient,
    *,
    only: str = "all",
    strict: bool = False,
    contact_email: str = "",
    changes_not_sent_for_review: bool = False,
) -> None:
    play, log = listing.play, client.log
    images: dict[str, dict[str, list[Path]]] = {}
    if only in ("all", "images"):
        for lang, loc in play.locales.items():
            ordered = {t: loc.images[t] for t in PLAY_IMAGE_TYPES if t in loc.images}
            images[lang] = resolve_groups(listing, ordered, check_play_image, f"Google Play ({lang})", log, strict, PLAY_SCREENSHOTS_MAX)

    edit = client.call("POST", "/edits", payload={}, note="new edit")
    edit_id = edit.get("id")
    if not edit_id:
        raise StoreError("Google Play API returned no edit id")
    committed = False
    try:
        ai_state = "aiGeneratedStateAiGeneratedDeveloperAttested" if play.images_ai_generated else "aiGeneratedStateNotAiGenerated"
        for lang, loc in play.locales.items():
            if only in ("all", "texts"):
                client.call(
                    "PUT",
                    f"/edits/{edit_id}/listings/{lang}",
                    payload={
                        "language": lang,
                        "title": loc.title,
                        "shortDescription": loc.short_description,
                        "fullDescription": loc.full_description,
                    },
                )
            for image_type, files in images.get(lang, {}).items():
                client.call("DELETE", f"/edits/{edit_id}/listings/{lang}/{image_type}", note="remove the current images")
                for f in files:
                    client.call(
                        "POST",
                        f"/edits/{edit_id}/listings/{lang}/{image_type}",
                        data=f.read_bytes(),
                        content_type="image/png",
                        upload=True,
                        query={"uploadType": "media", "aiGeneratedState": ai_state},
                        note=f.name,
                    )
        if only in ("all", "texts"):
            details: dict[str, str] = {"defaultLanguage": play.default_language, "contactWebsite": play.contact_website}
            if contact_email:
                details["contactEmail"] = contact_email
            else:
                log.warn("CONTACT_EMAIL is not set: the listing's support email is left as it is in Play Console")
            client.call("PATCH", f"/edits/{edit_id}/details", payload=details)
        query = {"changesNotSentForReview": "true"} if changes_not_sent_for_review else None
        try:
            client.call("POST", f"/edits/{edit_id}:commit", query=query, note="commit")
        except PlayApiError as e:
            if "changesNotSentForReview" in e.api_message:
                raise StoreError(f"{e}\n{NOT_SENT_FOR_REVIEW_HINT}") from e
            raise
        committed = True
    finally:
        if not committed:
            try:
                client.call("DELETE", f"/edits/{edit_id}", note="discard the edit")
            except StoreError as e:
                log.warn(f"could not delete edit {edit_id}: {e}")
    log.info(
        "Google Play listing "
        + ("checked (dry run, nothing sent)" if client.dry_run else "committed")
        + (" — not sent for review: send it from Play Console" if changes_not_sent_for_review and not client.dry_run else "")
    )


class DryRunTransport(Transport):
    """No network: answers like the API so the whole plan is printed."""

    def request(self, method: str, url: str, *, headers: dict[str, str] | None = None, body: bytes | None = None) -> Response:
        if method == "POST" and url.endswith("/edits"):
            return Response(200, b'{"id": "dry-run-edit"}')
        if "/upload/" in url:
            return Response(200, b'{"image": {"id": "dry-run-image"}}')
        return Response(200, b"{}")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--app", default="mobile", choices=list(APPS))
    parser.add_argument("--only", choices=["all", "texts", "images"], default="all")
    parser.add_argument("--dry-run", action="store_true", help="print the planned calls; no credentials, no network")
    parser.add_argument("--strict", action="store_true", help="fail when an image group in listing.json has no files")
    parser.add_argument(
        "--changes-not-sent-for-review",
        action="store_true",
        help="commit without sending for review (needed when Play has a rejected update); send it from Play Console",
    )
    args = parser.parse_args(argv)
    log = Log()

    def run() -> int:
        listing = load_listing(args.app)
        contact_email = os.environ.get("CONTACT_EMAIL", "").strip()
        transport: Transport
        token = None
        if args.dry_run:
            transport = DryRunTransport()
        else:
            key = os.environ.get("PLAY_SERVICE_ACCOUNT_JSON", "")
            if not key.strip():
                raise StoreError("PLAY_SERVICE_ACCOUNT_JSON is not set (or use --dry-run)")
            log.secret(key)
            transport = Transport()
            token = GoogleToken(key, transport, log)
        log.info(f"Google Play: {listing.play.package}, languages {', '.join(listing.play.locales)}, only {args.only}")
        client = PlayClient(listing.play.package, transport, log, token, args.dry_run)
        sync(
            listing,
            client,
            only=args.only,
            strict=args.strict,
            contact_email=contact_email,
            changes_not_sent_for_review=args.changes_not_sent_for_review,
        )
        return 0

    return exit_on_error(run, log)


if __name__ == "__main__":
    sys.exit(main())
