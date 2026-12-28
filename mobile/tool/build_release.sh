#!/usr/bin/env bash
# Release build of the mobile app with the right settings baked in, so a store build can never ship pointing at a
# local or staging API by mistake.
#
#   API_BASE_URL=https://api.<domain> tool/build_release.sh <staging|prod> [appbundle|apk|ipa]
#
# Optional: ERROR_TRACKING_DSN; BUILD_NUMBER overrides the number after "+" in pubspec (stores need it to grow with
# every upload). Android signing: android/key.properties or ANDROID_KEYSTORE_* (mobile/README.md). The iOS build needs
# macOS with Xcode; EXPORT_OPTIONS_PLIST signs the IPA for App Store Connect
# (.github/workflows/mobile-ios-release.yml sets it up); IOS_NO_CODESIGN=1 builds an unsigned archive instead.
set -euo pipefail
cd "$(dirname "$0")/.."

FLAVOR="${1:?usage: build_release.sh <staging|prod> [appbundle|apk|ipa]}"
TARGET="${2:-appbundle}"
[[ "$FLAVOR" == staging || "$FLAVOR" == prod ]] || { echo "flavor must be staging or prod" >&2; exit 2; }
[[ "$TARGET" == appbundle || "$TARGET" == apk || "$TARGET" == ipa ]] || { echo "target must be appbundle, apk or ipa" >&2; exit 2; }
: "${API_BASE_URL:?set API_BASE_URL, e.g. https://api.example.com}"
[[ "$API_BASE_URL" == https://* ]] || { echo "API_BASE_URL must be https" >&2; exit 2; }

# pubspec "1.2.0+14" -> "1.2.0 (14)", the X-App-Version the app sends to the API.
pub_version="$(grep -E '^version:' pubspec.yaml | awk '{print $2}')"
build_number="${BUILD_NUMBER:-${pub_version##*+}}"
app_version="${pub_version%%+*} (${build_number})"
env_name="$([[ "$FLAVOR" == prod ]] && echo production || echo staging)"

defines=(
  --dart-define=API_BASE_URL="$API_BASE_URL"
  --dart-define=APP_VERSION="$app_version"
  --dart-define=APP_ENV="$env_name"
  --dart-define=ERROR_TRACKING_DSN="${ERROR_TRACKING_DSN:-}"
)
if [[ "$TARGET" == ipa ]] && grep -qE '^  default-flavor:' pubspec.yaml; then
  # pubspec's default-flavor (for plain `flutter run` on Android) applies on iOS too, and the iOS project has no
  # flavor schemes, so Flutter would stop with "You cannot use the --flavor option". Drop it for this build only.
  cp pubspec.yaml pubspec.yaml.orig
  trap 'mv -f pubspec.yaml.orig pubspec.yaml' EXIT
  grep -vE '^  default-flavor:' pubspec.yaml.orig > pubspec.yaml
fi
# Never left empty: macOS ships bash 3.2, where "${empty[@]}" under set -u is an "unbound variable" error.
extra_args=(--build-number="$build_number")
# iOS has no flavors: one app, its API chosen by API_BASE_URL.
[[ "$TARGET" != ipa ]] && extra_args+=(--flavor "$FLAVOR")
if [[ "$TARGET" == ipa && -n "${EXPORT_OPTIONS_PLIST:-}" ]]; then
  extra_args+=(--export-options-plist="$EXPORT_OPTIONS_PLIST")
fi
# CI's compile check (.github/workflows/mobile-build.yml): an unsigned archive, no IPA.
[[ "$TARGET" == ipa && -n "${IOS_NO_CODESIGN:-}" ]] && extra_args+=(--no-codesign)

echo "building $TARGET · $FLAVOR · $app_version · $API_BASE_URL"
flutter build "$TARGET" --release "${extra_args[@]}" "${defines[@]}" --obfuscate --split-debug-info=build/symbols/"$FLAVOR"
