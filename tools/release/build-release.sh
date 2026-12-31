#!/usr/bin/env bash
# Builds a release: the product's images and the small release bundle, all named with the version, and sends them to
# the registry. Runs in the product's repository, on GitHub's machines. Docker must be logged in to the registry.
#
#   build-release.sh <project> <version> <registry> <commit>
#
# Which images there are is written in infra/deploy/images.conf: one line each, "<part> <Dockerfile> <folder>".
# Names may follow: values that the image needs while it is built, such as the public address a website calls. They are
# read from this job's environment. Anybody who has the image can read them, so never name a secret here.
# A version is built once: when its bundle is in the registry already, it must come from the same commit, and nothing
# is built again. The bundle is sent last, so a build that broke off never looks finished.
set -euo pipefail -f
stop() { echo "::error::$*"; exit 1; }
[ $# = 4 ] || { sed -n '5p' "$0"; exit 2; }
project="$1"; version="$2"; registry="$3"; commit="$4"
[[ "$project" =~ ^[a-z][a-z0-9]{1,15}$ ]] || stop "not a project's name"
[[ "$version" =~ ^(v[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}|sha-[0-9a-f]{7,40})$ ]] || stop "not a version"
[[ "$registry" =~ ^[a-z0-9][a-z0-9.:/_-]{1,120}$ ]] || stop "not a registry"
[[ "$commit" =~ ^[0-9a-f]{40}$ ]] || stop "not a whole commit id"
from=infra/deploy
for need in compose.yaml release.conf release.Dockerfile images.conf; do [ -s "$from/$need" ] || stop "$from/$need is missing"; done
MARK=org.opencontainers.image.revision
bundle="$registry/$project-release:$version"

if said="$(docker pull --quiet "$bundle" 2>&1)"; then
  made="$(docker image inspect -f "{{index .Config.Labels \"$MARK\"}}" "$bundle")"
  [ "$made" = "$commit" ] || stop "$version is in the registry already, made from another commit"
  echo "ALREADY BUILT: $version, from this same commit"
  exit 0
fi
# Only a clear "there is no such version" means that it was not built yet. A registry that is unwell must not lead to
# building, and overwriting, a version that exists.
grep -qiE 'manifest unknown|name unknown|no such manifest|manifest for .* not found|: not found$' <<< "$said" || stop "the registry did not say clearly whether $version exists, so nothing was built: $(tail -1 <<< "$said" | cut -c1-300)"

images=()
while read -r part file folder names || [ -n "$part" ]; do
  [[ -z "$part" || "$part" == \#* ]] && continue
  [[ "$part" =~ ^[a-z][a-z0-9-]{0,30}$ && "$part" != release ]] || stop "images.conf: not a part's name: $part"
  [[ -n "$folder" && "$file$folder" =~ ^[A-Za-z0-9._/-]+$ && "$file$folder" != *..* && "$file" != /* && "$folder" != /* ]] || stop "images.conf: $part: a line is <part> <Dockerfile> <folder> [NAME ...], inside the repository"
  [ -f "$file" ] && [ -d "$folder" ] || stop "images.conf: $part: $file or $folder is not there"
  values=()
  for name in $names; do
    [[ "$name" =~ ^[A-Z][A-Z0-9_]{0,60}$ && ! "$name" =~ (SECRET|TOKEN|PASSWORD|KEY) ]] || stop "images.conf: $part: not the name of a public value: $name"
    [ -n "${!name:-}" ] || stop "$part needs the value $name, and this job has none (a variable of the repository?)"
    export "${name?}"; values+=(--build-arg "$name") # Docker takes the value from the environment
  done
  image="$registry/$project-$part:$version"
  echo "building $project-$part"
  docker build --quiet --build-arg "APP_VERSION=$version" "${values[@]}" --label "$MARK=$commit" -t "$image" -f "$file" "$folder" > /dev/null < /dev/null
  images+=("$image")
done < "$from/images.conf"
[ "${#images[@]}" -gt 0 ] || stop "images.conf names no image"

work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
set +f
cp "$from/compose.yaml" "$from"/*.env.example "$work/"
[ ! -d "$from/conf" ] || cp -r "$from/conf" "$work/conf"
# The version is written by this job only.
if grep -q '^VERSION=' "$from/release.conf"; then stop "release.conf must not name a version: this job writes it"; fi
{ cat "$from/release.conf"; printf '\nVERSION=%s\n' "$version"; } > "$work/release.conf"
docker build --quiet --label "$MARK=$commit" -t "$bundle" -f "$from/release.Dockerfile" "$work" > /dev/null

for image in "${images[@]}" "$bundle"; do docker push --quiet "$image" > /dev/null || stop "could not send $image"; done
echo "BUILT $version: ${#images[@]} image(s) and the release bundle"
