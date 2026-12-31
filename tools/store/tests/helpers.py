"""Test helpers: synthetic PNGs, a throwaway app folder with a listing, and a scripted HTTP transport."""

from __future__ import annotations

import json
import struct
import zlib
from collections.abc import Callable
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

from common import AGE_RATING_BOOL_FIELDS, AGE_RATING_LEVEL_FIELDS, Response, Transport, url_path

AGE_RATING = {k: "NONE" for k in AGE_RATING_LEVEL_FIELDS} | {k: False for k in AGE_RATING_BOOL_FIELDS}


def png(width: int, height: int) -> bytes:
    """A valid one-colour PNG of the given size (tiny: rows compress to almost nothing)."""

    def chunk(kind: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)

    raw = (b"\x00" + b"\x00" * width) * height
    return (
        b"\x89PNG\r\n\x1a\n"
        + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 0, 0, 0, 0))
        + chunk(b"IDAT", zlib.compress(raw, 9))
        + chunk(b"IEND", b"")
    )


def write_png(path: Path, width: int, height: int) -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(png(width, height))
    return path


def merge(base: dict[str, Any], extra: dict[str, Any]) -> dict[str, Any]:
    """`extra` laid over `base`, dictionaries merged key by key, anything else replaced."""
    for key, value in extra.items():
        if isinstance(value, dict) and isinstance(base.get(key), dict):
            merge(base[key], value)
        else:
            base[key] = value
    return base


def make_app(
    root: Path,
    *,
    listing: dict[str, Any] | None = None,
    version: str = "1.2.3",
    localization: dict[str, Any] | None = None,
    english: bool = False,
) -> Path:
    """A synthetic `mobile/` app under root with pubspec, texts and a listing.json (overridable). Arabic only, unless
    `english` adds the second language to both stores."""
    app = root / "apps" / "mobile"
    store = app / "store"
    (store / "google-play").mkdir(parents=True, exist_ok=True)
    (store / "app-store").mkdir(parents=True, exist_ok=True)
    (app / "pubspec.yaml").write_text(f"name: demo\nversion: {version}+7\n", encoding="utf-8")
    (store / "google-play" / "full-description-ar.txt").write_text("وصف تجريبي للتطبيق.\n", encoding="utf-8")
    loc = {
        "locale": "ar-SA",
        "keywords": "تجربة,اختبار",
        "promotional_text": "نص ترويجي تجريبي.",
        "support_url": "https://example.test/support",
        "marketing_url": "https://example.test",
    }
    loc.update(localization or {})
    (store / "app-store" / "ar-SA.json").write_text(json.dumps(loc, ensure_ascii=False), encoding="utf-8")
    data = base_listing()
    if english:
        (store / "google-play" / "full-description-en.txt").write_text("A demo description.\n", encoding="utf-8")
        en = {"locale": "en-US", "keywords": "demo,test", "support_url": "https://example.test/en/support"}
        (store / "app-store" / "en-US.json").write_text(json.dumps(en), encoding="utf-8")
        merge(data, english_listing())
    merge(data, listing or {})
    (store / "listing.json").write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
    return store


def base_listing() -> dict[str, Any]:
    return {
        "google_play": {
            "package": "test.example.demo",
            "default_language": "ar",
            "contact_website": "https://example.test",
            "listings": {
                "ar": {
                    "title": "Demo",
                    "short_description": "وصف قصير تجريبي",
                    "full_description_file": "google-play/full-description-ar.txt",
                    "images": {
                        "featureGraphic": ["google-play/feature-graphic-1024x500.png"],
                        "phoneScreenshots": ["google-play/screenshot-*.png"],
                        "tenInchScreenshots": ["google-play/tablet-10-*.png"],
                    },
                },
            },
        },
        "app_store": {
            "bundle_id": "test.example.demo",
            "primary_category": "BUSINESS",
            "localizations": {
                "ar-SA": {
                    "name": "Demo",
                    "subtitle": "عنوان فرعي",
                    "privacy_policy_url": "https://example.test/privacy",
                    "description_file": "google-play/full-description-ar.txt",
                    "version_localization_file": "app-store/ar-SA.json",
                    "screenshots": {
                        "APP_IPHONE_67": ["app-store/iphone-69-*.png"],
                        "APP_IPAD_PRO_3GEN_129": ["app-store/ipad-13-*.png"],
                    },
                },
            },
            "age_rating": dict(AGE_RATING),
        },
    }


def english_listing() -> dict[str, Any]:
    """The second language of both stores, laid over base_listing()."""
    return {
        "google_play": {
            "listings": {
                "en-US": {
                    "title": "Demo EN",
                    "short_description": "A short demo description",
                    "full_description_file": "google-play/full-description-en.txt",
                    "images": {"phoneScreenshots": ["google-play/en-screenshot-*.png"]},
                },
            },
        },
        "app_store": {
            "localizations": {
                "en-US": {
                    "name": "Demo EN",
                    "privacy_policy_url": "https://example.test/en/privacy",
                    "description_file": "google-play/full-description-en.txt",
                    "version_localization_file": "app-store/en-US.json",
                    "screenshots": {"APP_IPHONE_67": ["app-store/en-iphone-69-*.png"]},
                },
            },
        },
    }


@dataclass
class Call:
    method: str
    url: str
    headers: dict[str, str]
    body: bytes | None

    @property
    def path(self) -> str:
        return url_path(self.url)

    def json(self) -> Any:
        return json.loads(self.body) if self.body else None

    def __str__(self) -> str:
        return f"{self.method} {self.path}"


@dataclass
class FakeTransport(Transport):
    """Records every request; `route` answers it (default: 200 with an empty JSON object)."""

    route: Callable[[Call], Response | None] = lambda call: None
    calls: list[Call] = field(default_factory=list)

    def request(self, method: str, url: str, *, headers: dict[str, str] | None = None, body: bytes | None = None) -> Response:
        call = Call(method, url, dict(headers or {}), body)
        self.calls.append(call)
        return self.route(call) or Response(200, b"{}")


def js(obj: Any, status: int = 200) -> Response:
    return Response(status, json.dumps(obj).encode())


class Lines:
    """Collects Log output."""

    def __init__(self) -> None:
        self.lines: list[str] = []

    def __call__(self, line: str) -> None:
        self.lines.append(line)

    @property
    def text(self) -> str:
        return "\n".join(self.lines)
