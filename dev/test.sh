#!/bin/sh
# Runs inside the "tests" container: sh /quarry/dev/test.sh [pest arguments]
# Unit and feature tests are independent, so they run side by side.
cd /panel || exit 1
if [ -z "$SKIP_MIGRATIONS" ]; then
    { php artisan migrate:fresh --seed --force && php artisan migrate --force --realpath --path=/ext/quarry/database/migrations; } > /tmp/migrate.log 2>&1 \
        || { tail -30 /tmp/migrate.log; exit 1; }
fi
pest() { php -d memory_limit=1G vendor/bin/pest --bootstrap vendor/autoload.php --colors=never "$@"; }
pest tests/Quarry/Unit > /tmp/unit.log 2>&1 & unit=$!
pest tests/Quarry/Feature "$@" > /tmp/feature.log 2>&1 & feature=$!
wait $unit; u=$?
wait $feature; f=$?
echo "== unit (exit $u)"; [ $u = 0 ] && tail -4 /tmp/unit.log || tail -60 /tmp/unit.log
echo "== feature (exit $f)"; [ $f = 0 ] && tail -40 /tmp/feature.log || grep -vE '^#[0-9]+ ' /tmp/feature.log | tail -${LINES_SHOWN:-120}
[ $u = 0 ] && [ $f = 0 ]
