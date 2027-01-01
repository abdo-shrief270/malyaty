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

**App Privacy** answers so far, for the files people attach to their records, for Claude and for push; add the rest when the app
is complete:

| Data type | Answer |
|---|---|
| User Content → Photos or Videos (on a record, or sent to Claude) | Collected, linked to the user, not used for tracking. Purpose: App Functionality |
| User Content → Other User Content (PDF and office files, what somebody writes to Claude and its answers) | The same |
| User Content → Audio Data | Not collected. The microphone is used by the phone's own speech recognition, and Apple may process the sound. The app gets only the words, and they count as a message once they are sent. We keep no sound |
| Identifiers → Device ID | Collected, linked to the user, not used for tracking. Purpose: App Functionality. Only after the user turns reminders on: the address push is sent to. Not yet, as iPhones get no push (`docs/store-release.md`, "Push on iPhones") |
| Location | Not through photos: the app removes the place from a JPEG photo before it is sent. A file from the file browser is sent as it is |

Messages and photos to Claude go through our server to Anthropic, to answer them, and only after the user agreed to that in
the app. The rest of the app works without it. Apple counts what a partner keeps as collected, and has no answer for
"optional" here. The data needed to answer (amounts, descriptions, contacts) goes with them, so remember Anthropic when you
add Financial Info and Contact Info. The names of the types were checked with Apple's page on 31 December 2026.

App Review wants to see that people are told about a third-party AI and agree before it gets their data (guideline 5.1.2(i)).
Say in the review notes (`STORE_REVIEW_NOTES`) where that is: the chat with Claude opens with the agreement, and **More** →
**Claude** takes it back. Leave the test account without an agreement, so that they see it.

iOS asks for the microphone and for speech recognition when somebody first taps the microphone. It asks for the camera
when somebody first takes a photo, never for the photo library: only the chosen photos reach the app. The texts are in
`ios/Runner/Info.plist`. App Review may want to see where the camera is used: a record → **Add files** → **Camera**.

## Releases

From GitHub Actions only: [`docs/store-release.md`](../../../../docs/store-release.md).
