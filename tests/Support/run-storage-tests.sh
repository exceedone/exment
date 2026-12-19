#!/bin/sh
# Runs the tests of the hybrid storage that convert real tables (Feature and Unit "Storage*Test"), one
# file per PHP process, each on a freshly initialised database. They are not transactional (they run
# DDL, and leave their tables), so a file is never run on what an earlier file left.
#
# Run it from the root of the host application, on a database that may be wiped:
#
#   EXMENT_TEST_CONVERSION_DATABASE=exment_test sh vendor/exceedone/exment/tests/Support/run-storage-tests.sh [INDEX COUNT]
#
# INDEX COUNT (optional, e.g. "1 2"): run only the shard INDEX of COUNT. The files left after STORAGE_TEST_SKIP
# and STORAGE_TEST_FILTER are dealt out in their order (the 1st to shard 1, the 2nd to shard 2, ...), so the
# shards together run every file once. Without them, every file runs.
#
# EXMENT_TEST_CONVERSION_DATABASE   the database to wipe and use; its name must contain "test" (it is also the guard)
# EXMENT_TEST_CONVERSION_HOSTS      host names to accept besides loopback (a CI database is a docker service: "mysql")
# EXMENT_TEST_CONVERSION_PORT       optional, the port the connection must have
# STORAGE_TEST_FILTER               only the files whose name contains this text
# STORAGE_TEST_SKIP                 names (space separated) to leave out; default: StorageRestoreRoundTripTest
#                                   (it runs the real backup and restore, which need the client of the same version as the server)
# STORAGE_TEST_ALLOW_ALL_SKIPPED    files that may skip every test; default: StorageConversionHttpTest (it skips itself when the
#                                   host binds conversion execution), StorageLargeScaleTest (opt-in, large data) and
#                                   StorageSqlServerIndexWarningPageTest (only a SQL Server that is not Enterprise runs it)
# EXMENT_TESTS_DIR                the folder tests of exment (default vendor/exceedone/exment/tests)
#
# Exit code 0 only when every file ended with its PHPUnit summary and without a failure, an error or a risky
# test, and the guards passed. Never run two engines at the same time on one machine (the files and the
# maintenance mode are shared).
set -u

: "${EXMENT_TEST_CONVERSION_DATABASE:?set EXMENT_TEST_CONVERSION_DATABASE to the database to wipe (its name must contain test)}"
case "$EXMENT_TEST_CONVERSION_DATABASE" in
    *test*) ;;
    *) echo "::error::EXMENT_TEST_CONVERSION_DATABASE must contain 'test': $EXMENT_TEST_CONVERSION_DATABASE"; exit 2 ;;
esac

SHARD_INDEX=${1:-1}
SHARD_COUNT=${2:-1}
case "$SHARD_INDEX$SHARD_COUNT" in
    *[!0-9]*) echo "::error::the shard must be two numbers, INDEX COUNT: $*"; exit 2 ;;
esac
if [ "$SHARD_COUNT" -lt 1 ] || [ "$SHARD_INDEX" -lt 1 ] || [ "$SHARD_INDEX" -gt "$SHARD_COUNT" ]; then
    echo "::error::the shard must be 1 <= INDEX <= COUNT: $*"
    exit 2
fi

TESTS=${EXMENT_TESTS_DIR:-vendor/exceedone/exment/tests}
FILTER=${STORAGE_TEST_FILTER:-}
SKIP=${STORAGE_TEST_SKIP-StorageRestoreRoundTripTest}
ALLOW_ALL_SKIPPED=${STORAGE_TEST_ALLOW_ALL_SKIPPED-StorageConversionHttpTest StorageLargeScaleTest StorageSqlServerIndexWarningPageTest}
LOG=${TMPDIR:-/tmp}/storage-tests.$$
mkdir -p "$LOG"

export APP_ENV=testing
export EXMENT_TEST_ENABLE_CONVERSION=1
export DB_DATABASE="$EXMENT_TEST_CONVERSION_DATABASE"

if ! php "$TESTS/Support/storage-guard-check.php"; then
    echo "::error::the guards of the conversion tests do not pass: every test would skip itself"
    exit 1
fi

failed=0
ran=0
seen=0
all_started=$(date +%s)
if [ "$SHARD_COUNT" -gt 1 ]; then echo "shard $SHARD_INDEX of $SHARD_COUNT"; fi
# R3MultiValueWorkflowAuthorityTest needs the fixture table of the first slice (a table with index DDL and a
# workflow, provisioned outside any transaction): it skips on a database without it, so it runs here, on its own
# database, with the fixture provisioned and its absence a failure.
# MigrateFromOldSchemaTest makes the schema of an older version (6.2) out of the database and migrates it to the
# end; RestoreOldBackupsTest restores backups of the older versions (6.2, 7.x), which replaces the whole database:
# they run here, on a database of their own.
for file in "$TESTS"/Feature/Storage*Test.php "$TESTS"/Unit/Storage*Test.php "$TESTS"/Unit/R3MultiValueWorkflowAuthorityTest.php "$TESTS"/Feature/MigrateFromOldSchemaTest.php "$TESTS"/Feature/RestoreOldBackupsTest.php; do
    [ -f "$file" ] || continue
    name=$(basename "$file" .php)
    case " $SKIP " in *" $name "*) echo "skip   $name (STORAGE_TEST_SKIP)"; continue ;; esac
    if [ -n "$FILTER" ]; then
        case "$name" in *"$FILTER"*) ;; *) continue ;; esac
    fi
    # the files are dealt out to the shards in turn
    seen=$((seen + 1))
    [ $(( (seen - 1) % SHARD_COUNT + 1 )) -eq "$SHARD_INDEX" ] || continue
    started=$(date +%s)

    if ! php artisan db:wipe --force > "$LOG/$name.init" 2>&1 \
        || ! CACHE_STORE=file CACHE_DRIVER=file php artisan exment:inittest --yes >> "$LOG/$name.init" 2>&1; then
        echo "::error::the test database could not be initialised for $name"
        tail -20 "$LOG/$name.init"
        failed=$((failed + 1))
        continue
    fi

    case "$name" in
        R3MultiValueWorkflowAuthorityTest)
            if ! php "$TESTS/Support/provision-hybrid-p1-fixture.php" --yes >> "$LOG/$name.init" 2>&1; then
                echo "::error::the fixture of the first slice could not be provisioned for $name"
                tail -20 "$LOG/$name.init"
                failed=$((failed + 1))
                continue
            fi
            export EXMENT_REQUIRE_HYBRID_FIXTURE=1
            ;;
        *) unset EXMENT_REQUIRE_HYBRID_FIXTURE ;;
    esac

    ran=$((ran + 1))
    php -d memory_limit=3G vendor/bin/phpunit "$file" --no-progress --colors=never >"$LOG/$name.out" 2>&1
    took="($(( $(date +%s) - started )) s)"
    # PHPUnit 11 prints "OK (n tests, ...)", or "OK, but ..." / "Tests: ..." with FAILURES!, ERRORS! or warnings.
    # A test that ends the process leaves no summary at all: that is a failure too.
    if ! grep -qE '^(OK|Tests: [0-9]+)' "$LOG/$name.out"; then
        echo "FAIL   $name: PHPUnit ended without its summary (a test ended the process?) $took"
        tail -15 "$LOG/$name.out"
        failed=$((failed + 1))
    elif grep -qE '^(FAILURES!|ERRORS!)' "$LOG/$name.out" || grep -qE '^(There w(as|ere) [0-9]+ (failure|error|risky))' "$LOG/$name.out"; then
        echo "FAIL   $name: $(grep -E '^Tests: ' "$LOG/$name.out" | tail -1) $took"
        # the failures with their message and line (the log stays on the runner only); a parity test lists every
        # difference it found in its one failure, so more than a screen
        sed -n '/^There w\(as\|ere\) [0-9]* \(failure\|error\|risky\)/,/^\(FAILURES!\|ERRORS!\)/p' "$LOG/$name.out" | head -600
        failed=$((failed + 1))
    else
        summary=$(grep -E '^(OK|Tests: )' "$LOG/$name.out" | tail -1)
        total=$(echo "$summary" | sed -n 's/^Tests: \([0-9][0-9]*\),.*/\1/p')
        skipped=$(echo "$summary" | sed -n 's/.*Skipped: \([0-9][0-9]*\).*/\1/p')
        # a file whose tests all skip proves nothing (the way a failing guard looks): only the files named here may
        if [ -n "$total" ] && [ "$total" = "$skipped" ]; then
            case " $ALLOW_ALL_SKIPPED " in
                *" $name "*) echo "ok     $name: every test skipped (allowed): $summary $took" ;;
                *) echo "FAIL   $name: every test skipped: $summary $took"; failed=$((failed + 1)) ;;
            esac
        else
            echo "ok     $name: $summary $took"
        fi
    fi
    # what a test measured on this database (lines "FACT ..." on its standard error), shown pass or fail
    grep -E '^FACT ' "$LOG/$name.out" | head -40 || true
done

echo "files run: $ran, failed: $failed, $(( ($(date +%s) - all_started) / 60 )) min (logs: $LOG)"
if [ "$ran" -eq 0 ]; then
    echo "::error::no test file was run (the filter, or the folder $TESTS)"
    exit 1
fi
[ "$failed" -eq 0 ]
