#!/usr/bin/env bash
# Optional. The deployed UI already lives in public/js and public/css.
# Use this only if you change resources/client and have Node locally.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
cp -R "$root/resources/client/." "$tmp/src"
cd "$tmp"
npm init -y >/dev/null
npm install esbuild preact --silent

./node_modules/.bin/esbuild src/main.jsx \
  --bundle --format=esm --minify \
  --outfile="$root/public/js/app.js" \
  --jsx=automatic --jsx-import-source=preact

./node_modules/.bin/esbuild src/simulation.worker.js \
  --bundle --format=esm --minify \
  --outfile="$root/public/js/simulation.worker.js"

{
  cat "$root/resources/client/style.css"
  echo
  cat "$root/resources/client/simulation.css"
  echo
  cat "$root/resources/client/navigation.css"
  echo
  cat "$root/resources/client/auction.css"
  echo
  cat "$root/resources/client/auction-layout.css"
  echo
  cat "$root/resources/client/strategy.css"
  echo
  cat "$root/resources/client/simulation-mode.css"
  echo
  cat "$root/resources/client/random-auction.css"
  echo
  cat "$root/resources/client/league-settings.css"
  echo
  cat "$root/resources/client/updates.css"
  echo
  cat "$root/resources/client/injuries.css"
  echo
  cat "$root/resources/client/overrides.css"
  echo
} > "$root/public/css/app.css"

echo "Wrote public/js/app.js, public/js/simulation.worker.js and public/css/app.css"
