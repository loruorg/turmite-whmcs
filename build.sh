#!/usr/bin/env bash
# Builds dist/turmite.zip. Its root is the root folder of WHMCS.
set -euo pipefail

cd "$(dirname "$0")"
mkdir -p dist
rm -f dist/turmite.zip
find modules -type f ! -name .DS_Store | LC_ALL=C sort | zip -qX dist/turmite.zip -@
echo "$PWD/dist/turmite.zip"
