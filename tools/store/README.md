# Store listing tools

Push the app's store listing, in Arabic and English, from the repository to Google Play and App Store Connect. Run
from GitHub Actions → **Store listing** (`.github/workflows/store-listing.yml`); CI (**Store tools**) lints, tests and
dry-runs them.

```sh
pip install -r tools/store/requirements.txt
python tools/store/play_listing.py --dry-run                 # Google Play
python tools/store/asc_listing.py  --dry-run --only images   # App Store Connect
```

Flags: `--only all|texts|images`, `--dry-run` (prints every call, needs no credentials, sends nothing), `--strict`
(fail when an image group has no files instead of skipping it); Play: `--changes-not-sent-for-review`; App Store:
`--whats-new LOCALE=TEXT` (once per locale) and `--print-localizations` (the version texts as JSON, for the iOS
release workflow).

## `apps/mobile/store/listing.json`

Paths are relative to `apps/mobile/store/`. Each language has its own entry, and the long texts live in files that both
stores share: the full description of a language is one file (`google-play/<language>/full-description.txt`), and an
App Store locale's keywords, promotional text and support and marketing URLs are in `app-store/<locale>.json`.

| Key | Meaning |
|---|---|
| `google_play.package`, `default_language` (`ar`) | the app, and the language Play falls back to |
| `google_play.contact_website` | website; the support email comes from `CONTACT_EMAIL` |
| `google_play.images_ai_generated` | declared with each image upload (false: real app screens) |
| `google_play.listings.<language>` | one listing per Play language (`ar`, `en-US`) |
| … `title` (≤ 30), `short_description` (≤ 80), `full_description_file` (≤ 4000) | listing texts |
| … `images` | `icon`, `featureGraphic`, `phoneScreenshots`, `sevenInchScreenshots`, `tenInchScreenshots` → glob patterns |
| `app_store.bundle_id`, `primary_category` | the app and its App Store category id (`FINANCE`) |
| `app_store.content_rights_declaration` | `DOES_NOT_USE_THIRD_PARTY_CONTENT` or `USES_THIRD_PARTY_CONTENT` |
| `app_store.copyright` | `{year}` becomes the current year |
| `app_store.age_rating` | every `AgeRatingDeclaration` answer (Apple's 2025 questionnaire): levels `NONE` … `FREQUENT_OR_INTENSE`, booleans, `ageRatingOverrideV2` |
| `app_store.localizations.<locale>` | one entry per App Store locale (`ar-SA`, `en-US`) |
| … `name`, `subtitle` (≤ 30 each), `privacy_policy_url` | app information |
| … `description_file`, `version_localization_file` | the shared text files above (keywords ≤ 100, promotional text ≤ 170) |
| … `screenshots` | `APP_IPHONE_67` (6.9": 1320×2868, 1290×2796, 1260×2736) and `APP_IPAD_PRO_3GEN_129` (13": 2064×2752, 2048×2732) → glob patterns |

Image patterns match in natural file-name order (`phone-2` before `phone-10`); each group with files replaces the
store's group as a whole, and a group with no files is left untouched (a warning). Sizes are checked before anything
is sent: Play icon 512×512, feature graphic 1024×500, screenshots 320–3840 px with the long side at most twice the
short; App Store sizes as above (portrait or landscape).

## Calls

**Google Play** (androidpublisher v3): `edits.insert` → per language `edits.listings.update`, then per image type
`edits.images.deleteall` and `edits.images.upload` per file → `edits.details.patch` → `edits.commit`
(`edits.delete` on failure). Auth: the service-account key signs a JWT exchanged for an OAuth token.

**App Store Connect**: `GET /v1/apps?filter[bundleId]` → `PATCH /v1/apps/{id}` (content rights) →
`GET /v1/apps/{id}/appInfos` (the one in `PREPARE_FOR_SUBMISSION` or another editable state) → `PATCH /v1/appInfos/{id}`
(primary category) → per locale, app info localization `PATCH`/`POST` → `GET …/ageRatingDeclaration`, `PATCH
/v1/ageRatingDeclarations/{id}` → editable `appStoreVersions` (or `POST` one for pubspec's version) → per locale,
version localization `PATCH`/`POST` → `appStoreReviewDetail` `PATCH`/`POST` → per locale and display type: screenshot
set (get or `POST`), `DELETE` its screenshots, then per file `POST /v1/appScreenshots` → the upload operations' `PUT`s →
`PATCH` uploaded + MD5 → poll `assetDeliveryState` → `PATCH …/relationships/appScreenshots` (order). Auth: an ES256
JWT from the API key.

Only field names are printed, never values; registered secrets are also masked in any output.
