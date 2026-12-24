#!/bin/sh
# The tests that need a running Meilisearch (unittest.yml, the job "meili"; by hand: in the folder of the site, with the
# test data (exment:inittest), MEILISEARCH_HOST and MEILISEARCH_KEY).
# Fails when a test fails, when PHPUnit ends without its summary, and when a single test is skipped.
export EXMENT_TEST_MEILISEARCH=1
tests=vendor/exceedone/exment/tests
failed=0
files=0
for file in $(grep -rl --include='*Test.php' 'use MeiliServer;' "$tests" | sort); do
    files=$((files + 1))
    echo "== $file"
    out=$(php -d memory_limit=1024M ./vendor/bin/phpunit --no-progress --colors=never --display-skipped "$file" 2>&1)
    code=$?
    printf '%s\n' "$out"
    if [ "$code" -ne 0 ] || ! printf '%s\n' "$out" | grep -qE '^OK \([1-9][0-9]* tests?, '; then
        echo "FAIL   $file (a failure, a skipped test, or no summary)"
        failed=$((failed + 1))
    fi
done
echo "meili files run: $files, failed: $failed"
[ "$files" -ge 5 ] && [ "$failed" -eq 0 ]
