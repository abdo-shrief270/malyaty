#!/bin/sh
# Installs Typst, which makes the PDFs (app/Modules/Kernel/Pdf/PdfRenderer.php): one static program, Apache 2.0. The version
# and the checksums belong together. Needs curl, tar and xz, and the right to write to /usr/local/bin.
set -eu
version=v0.15.1
case "$(uname -m)" in
  x86_64)        target=x86_64-unknown-linux-musl;  sum=a6d077d0a95eed5a2eba715b2dae06be954f624ccbf85758a03f389ded33118c ;;
  aarch64|arm64) target=aarch64-unknown-linux-musl; sum=5aa8d74a3d906e60ea12a66ac2f37f8eef1b14cbad7182a745e393a10c23dcee ;;
  *) echo "No Typst for $(uname -m)" >&2; exit 1 ;;
esac
folder="$(mktemp -d)"
trap 'rm -rf "$folder"' EXIT
curl -fsSL --retry 3 -o "$folder/typst.tar.xz" "https://github.com/typst/typst/releases/download/$version/typst-$target.tar.xz"
echo "$sum  $folder/typst.tar.xz" | sha256sum -c - > /dev/null
tar -xJf "$folder/typst.tar.xz" -C "$folder" --strip-components=1
install -m 0755 "$folder/typst" /usr/local/bin/typst
typst --version
