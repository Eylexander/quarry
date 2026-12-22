#!/bin/sh
# Fetches the released panel into .dev/panel and builds what this extension needs from it: the
# SDK, which is not on npm. With --php it only fetches the panel, which is all the PHP tests need.
set -e
cd "$(dirname "$0")/.."
version=v2.0.0
commit=21303c33a5202a54a65ca01fdd13bbae56174805
[ -d .dev/panel ] || git clone --quiet --depth 1 --branch $version https://github.com/pterodactyl/panel.git .dev/panel
[ "$(git -C .dev/panel rev-parse HEAD)" = $commit ] || { echo ".dev/panel is not panel $version ($commit)." >&2; exit 1; }
touch .dev/panel/.env
[ "$1" = --php ] && exit
(cd .dev/panel && npm ci --no-audit --no-fund && node scripts/generate-core-classes.mjs && npm run sdk:testing)
npm ci --no-audit --no-fund
