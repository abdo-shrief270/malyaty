# App Store listing (`com.malyaty.app`)

The listing as the repository holds it, in Arabic (`ar-SA`) and English (`en-US`). Actions → **Store listing** sends
it to App Store Connect from [`../listing.json`](../listing.json) and the files it points to: change them here, never
only in App Store Connect.

The texts are a first draft written from the scope, before product design and branding. Review them before the first
submission.

## What each locale has

| | Arabic (`ar-SA`) | English (`en-US`) |
|---|---|---|
| Name, subtitle (≤ 30 each), privacy policy URL | `app_store.localizations.ar-SA` in `listing.json` | `app_store.localizations.en-US` |
| Description (≤ 4000, shared with Google Play) | [`../google-play/ar/full-description.txt`](../google-play/ar/full-description.txt) | [`../google-play/en-US/full-description.txt`](../google-play/en-US/full-description.txt) |
| Keywords (≤ 100), promotional text (≤ 170), support and marketing URLs | [`ar-SA.json`](ar-SA.json) | [`en-US.json`](en-US.json) |
| 6.9" iPhone screenshots (1320×2868) | `ar-SA/iphone-69-*.png` | `en-US/iphone-69-*.png` |
| 13" iPad screenshots (2064×2752) | `ar-SA/ipad-13-*.png` | `en-US/ipad-13-*.png` |

For the whole app, `listing.json` also sets the primary category (`FINANCE`), the content rights declaration, the
copyright line and every age rating answer (Apple's 2025 questionnaire; none of the listed content applies).

No screenshots are in the repository yet: they are taken from the finished screens. Until then **Store
listing** skips each empty set with a warning, and a submission for review (which runs with `--strict`) stops.

## What Store listing sets

On the version being prepared (it creates one for pubspec's version when there is none): content rights, category,
name, subtitle and privacy policy URL per locale, the age rating, the version texts per locale (with "what's new"
from the workflow's inputs, ignored for the first version), the copyright, App Review information from the
`STORE_REVIEW_*` secrets, and the screenshot sets, each replaced as a whole in file-name order.

App information can change only while a version is being prepared; otherwise the run warns and leaves it.

## Set by hand in App Store Connect

Apple's API cannot do these: the app record itself (Apps → New App, after registering the bundle ID), **App
Privacy**, **Pricing and Availability**, and the Digital Services Act trader status when the app is offered in an EU
country.

**App Privacy** answers so far, for the files people attach to their records and for push; add the rest when the app is complete:

| Data type | Answer |
|---|---|
| User Content → Photos or Videos | Collected, linked to the user, not used for tracking. Purpose: App Functionality |
| User Content → Other User Content (PDF and office files) | The same |
| Identifiers → Device ID | Collected, linked to the user, not used for tracking. Purpose: App Functionality. Only after the user turns reminders on: the address push is sent to. Not yet, as iPhones get no push (`docs/store-release.md`, "Push on iPhones") |
| Location | Not through photos: the app removes the place from a JPEG photo before it is sent. A file from the file browser is sent as it is |

iOS asks for the camera when somebody first takes a photo, never for the photo library: only the chosen photos reach the
app. The texts are in `ios/Runner/Info.plist`. App Review may want to see where the camera is used: a record → **Add
files** → **Camera**.

## Releases

From GitHub Actions only: [`docs/store-release.md`](../../../../docs/store-release.md).
