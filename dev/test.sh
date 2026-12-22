#!/bin/sh
# Runs inside the "tests" container: sh /quarry/dev/test.sh [pest arguments]
# The unit tests and both halves of the feature tests run side by side, the halves each on a
# database of their own.
cd /panel || exit 1

# Rebuilding the databases takes most of the time, so only do it when a migration changed.
migrations=$(cat /ext/quarry/database/migrations/* | sha1sum)
if [ "$migrations" != "$(cat /tmp/migrated 2>/dev/null)" ]; then
    for database in testing testing_b; do
        export DB_DATABASE=$database
        { php artisan migrate:fresh --seed --force && php artisan migrate --force --realpath --path=/ext/quarry/database/migrations; } > /tmp/migrate-$database.log 2>&1 \
            || { tail -30 /tmp/migrate-$database.log; exit 1; }
    done
    echo "$migrations" > /tmp/migrated
fi

run() { # name database paths... -- pest arguments
    name=$1; export DB_DATABASE=$2; shift 2
    php -d memory_limit=1G vendor/bin/pest --bootstrap vendor/autoload.php --colors=never "$@" > /tmp/$name.log 2>&1
    echo $? > /tmp/$name.exit
}
cd tests/Quarry/Feature && packs='tests/Quarry/Feature/PackTest.php tests/Quarry/Feature/PackRemovalTest.php tests/Quarry/Feature/LanguageTest.php tests/Quarry/Feature/ConfigTest.php tests/Quarry/Feature/CurseForgeTest.php' && others=$(ls *Test.php | grep -vE '^(Pack|PackRemoval|Language|Config|CurseForge)Test' | sed 's#^#tests/Quarry/Feature/#') && cd /panel || exit 1
run unit testing tests/Quarry/Unit &
run packs testing $packs "$@" &
run others testing_b $others "$@" &
wait

failed=0
for name in unit packs others; do
    code=$(cat /tmp/$name.exit)
    echo "== $name (exit $code)"
    if [ "$code" = 0 ]; then
        tail -4 /tmp/$name.log
    else
        failed=1
        grep -vE '^#[0-9]+ |✓' /tmp/$name.log | tail -"${LINES_SHOWN:-120}"
    fi
done
exit $failed
