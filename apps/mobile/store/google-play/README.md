# Google Play listing (`com.malyaty.app`)

The listing as the repository holds it, in Arabic (default) and English. Texts and images are sent to Play Console by
Actions → **Store listing**, from [`../listing.json`](../listing.json) and the files it points to: change them here,
never only in Play Console.

The texts are a first draft written from the scope, before product design and branding. Review them before the first
submission.

## What each language has

| | Arabic (`ar`) | English (`en-US`) |
|---|---|---|
| App name (≤ 30), short description (≤ 80) | `google_play.listings.ar` in `listing.json` | `google_play.listings.en-US` |
| Full description (≤ 4000) | [`ar/full-description.txt`](ar/full-description.txt) | [`en-US/full-description.txt`](en-US/full-description.txt) |
| Feature graphic (1024×500) | `ar/feature-graphic-1024x500.png` | `en-US/feature-graphic-1024x500.png` |
| Phone screenshots | `ar/phone-*.png` | `en-US/phone-*.png` |
| Tablet screenshots | `ar/tablet-7-*.png`, `ar/tablet-10-*.png` | `en-US/tablet-7-*.png`, `en-US/tablet-10-*.png` |

The app icon (`icon-512.png`, 512×512) is shared. The icon and the feature graphics are in the repository, made from
the logo files in [`docs/design/logo/`](../../../../docs/design/logo/) (see `docs/06-design-system.md`, section 9); export
the feature graphics again if the name or the line under it changes. No screenshots are in the repository yet: they
are taken from the finished screens. Until then **Store listing** skips each empty image group with a warning.
Screenshots are sent in file-name order (`phone-1-…`, `phone-2-…`), 320 to 3840 px with the long side at most twice
the short.

## Set by hand in Play Console

The Play API cannot set these:

- **Category:** Finance. **Tags:** chosen in Play Console.
- **App content:** privacy policy URL, ads (none), app access (a synthetic test account for the reviewers), content
  rating, target audience (18 and over), financial features declaration, data safety, government app (no).
- **Data safety** follows what the app really collects. Fill the form when the app is complete, keep the answers in
  this file, and update both whenever the app starts collecting something new. Answers so far:

  | Data type | Answer |
  |---|---|
  | Photos and videos → Photos | Collected, not shared, optional. Purpose: app functionality (a photo of a receipt on a record, or one sent to Claude) |
  | Messages → Other in-app messages | Collected, not shared, optional. Purpose: app functionality (what somebody writes to Claude, and its answers) |
  | Files and docs | Collected, not shared, optional. Purpose: app functionality (a PDF or an office file on a record) |
  | Device or other IDs | Collected, not shared, optional. Purpose: app functionality. Only after the user turns reminders on: Firebase's installation id and the address push is sent to. It is deleted when the user signs out or removes the phone |
  | Location | Not collected through photos: the app removes the place, the phone's model and the like from a JPEG photo before it is sent. A file picked in the file browser is sent as it is |
  | Audio files → Voice or sound recordings | Not collected. The microphone is used by the phone's own speech recognition, which may send the sound to its maker. The app gets only the words, and they count as a message once they are sent. We keep no sound |

  What is collected is encrypted on its way, kept on the server (not "processed ephemerally"), and the user can delete it.
- **Google as a processor:** push goes through Firebase Cloud Messaging, with the title and the second line of a notification (a name,
  never an amount). Analytics and delivery statistics are off. That is a service provider in Google's sense, so "not shared".
- **Claude and data safety.** Messages and photos to Claude go through our server to Anthropic, to answer them, and only
  after the user agreed to that in the app. The rest of the app works without it. Google does not count a service provider
  that works on our behalf as "shared": check that against Anthropic's terms when you fill the form. The data needed to
  answer (amounts, descriptions, contacts) goes with them, so remember Anthropic when you add the rows for financial and
  personal info. The names of the types were checked with Google's help page on 31 December 2026.
- **AI-generated content policy:** an app in which chatting with an AI is central must let people report an offensive answer
  without leaving the app. "Report" under each answer does that, and the report arrives at
  `/admin/feedback`. Google expects the reports to be read and acted on.
- **Photo and video permissions declaration:** not needed. The app asks for no photo, storage or camera permission: it
  uses the system's photo picker and camera app. `AndroidManifest.xml` removes the ones a package brings. If Play
  Console asks all the same, a permission came back: look at the merged manifest.

The contact website (`google_play.contact_website`) and support email (the repository variable `CONTACT_EMAIL`) are
sent by **Store listing**.

## Releases

From GitHub Actions only: [`docs/store-release.md`](../../../../docs/store-release.md).
