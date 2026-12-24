#!/bin/sh
# Checks the built extension and packs it into build/, with a bare copy of the released panel.
# Needs nothing but Docker and a finished "npm run build".
set -e
cd "$(dirname "$0")/.."
rm -rf build && mkdir -p build/quarry
cp -r extension.json composer.json src routes resources database dist build/quarry/
# The panel only packs certain folders, so the license goes into one of them.
cp LICENSE build/quarry/resources/
chmod -R a+rwX build
MSYS_NO_PATHCONV=1 docker run --rm --entrypoint sh -e APP_KEY=base64:cXVhcnJ5LWRldi1vbmx5LWtleS0zMi1ieXRlcyEhISE= -e CACHE_STORE=array \
    -v "$(pwd -W 2>/dev/null || pwd)/build:/build" ghcr.io/pterodactyl/panel:v2.0.0 -c '
    php artisan p:extension:doctor /build/quarry &&
    php artisan p:extension:pack /build/quarry --output="/build/quarry-$(php -r "echo json_decode(file_get_contents(\"/build/quarry/extension.json\"))->version;").pteroext"'
rm -rf build/quarry
ls -l build
