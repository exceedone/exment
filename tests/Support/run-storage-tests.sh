#!/bin/sh
# Runs the tests of the hybrid storage that convert real tables (Feature and Unit "Storage*Test"), one
# file per PHP process, each on a freshly initialised database. They are not transactional (they run
# DDL, and leave their tables), so a file is never run on what an earlier file left.
#
# Run it from the root of the host application, on a database that may be wiped:
#
#   EXMENT_TEST_CONVERSION_DATABASE=exment_test sh vendor/exceedone/exment/tests/Support/run-storage-tests.sh [INDEX COUNT]
#
# INDEX COUNT (optional, e.g. "1 2"): run only the shard INDEX of COUNT. The files left after STORAGE_TEST_SKIP,
# STORAGE_TEST_FILTER and the files that would only skip here are dealt out by their weight: the heavy ones first,
# then each file to the shard with the least so far (every shard works out the same deal), so the shards together
# run every file once. Without them, every file runs.
#
# Without a dump, most of the time of a file is the fresh database (db:wipe and exment:inittest, 60-200 s on the CI
# runners), not its tests. With STORAGE_TEST_DUMP it is restored for each file instead (seconds). A file whose tests would all skip on this database is left out before it, when that is known from
# the environment (StorageLargeScaleTest without EXMENT_TEST_LARGE_ROWS, StorageSqlServerIndexWarningPageTest
# off SQL Server).
#
# EXMENT_TEST_CONVERSION_DATABASE   the database to wipe and use; its name must contain "test" (it is also the guard)
# EXMENT_TEST_CONVERSION_HOSTS      host names to accept besides loopback (a CI database is a docker service: "mysql")
# EXMENT_TEST_CONVERSION_PORT       optional, the port the connection must have
# STORAGE_TEST_DUMP                 optional: a dump (SQL) of the database as exment:inittest made it, with the same environment;
#                                   restore-test-database.php puts it back before each file. MySQL and MariaDB
# STORAGE_TEST_FILTER               only the files whose name contains this text
# STORAGE_TEST_SKIP                 names (space separated) to leave out; default: StorageRestoreRoundTripTest
#                                   (it runs the real backup and restore, which need the client of the same version as the server)
# STORAGE_TEST_ALLOW_ALL_SKIPPED    files that may skip every test; default: StorageConversionHttpTest (it skips itself when the
#                                   host binds conversion execution), StorageLargeScaleTest (opt-in, large data) and
#                                   StorageSqlServerIndexWarningPageTest (only a SQL Server that is not Enterprise runs it)
# STORAGE_TEST_HEAVY                names (space separated) that take about twice as long as a file (dealt first, as 2);
#                                   default: RestoreOldBackupsTest (it restores several backups)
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
DUMP=${STORAGE_TEST_DUMP:-}
SKIP=${STORAGE_TEST_SKIP-StorageRestoreRoundTripTest}
ALLOW_ALL_SKIPPED=${STORAGE_TEST_ALLOW_ALL_SKIPPED-StorageConversionHttpTest StorageLargeScaleTest StorageSqlServerIndexWarningPageTest}
HEAVY=${STORAGE_TEST_HEAVY-RestoreOldBackupsTest}
LOG=${TMPDIR:-/tmp}/storage-tests.$$
mkdir -p "$LOG"

export APP_ENV=testing
export EXMENT_TEST_ENABLE_CONVERSION=1
export DB_DATABASE="$EXMENT_TEST_CONVERSION_DATABASE"

if ! guard=$(php "$TESTS/Support/storage-guard-check.php"); then
    echo "$guard"
    echo "::error::the guards of the conversion tests do not pass: every test would skip itself"
    exit 1
fi
echo "$guard"
DRIVER=$(echo "$guard" | sed -n 's/^driver=\([^ ]*\) .*/\1/p' | head -1)

failed=0
ran=0
all_started=$(date +%s)
if [ "$SHARD_COUNT" -gt 1 ]; then echo "shard $SHARD_INDEX of $SHARD_COUNT"; fi
# R3MultiValueWorkflowAuthorityTest needs the fixture table of the first slice (a table with index DDL and a
# workflow, provisioned outside any transaction): it skips on a database without it, so it runs here, on its own
# database, with the fixture provisioned and its absence a failure.
# MigrateFromOldSchemaTest makes the schema of an older version (6.2) out of the database and migrates it to the
# end; RestoreOldBackupsTest restores backups of the older versions (6.2, 7.x), which replaces the whole database:
# they run here, on a database of their own.
# ImportKeyKeepsIdTest, HiddenReferencesTest and NumbersOfJsonTablesTest make tables of every form of the storage (IsolatedStorageFixture,
# TablesOfEveryStorage) and skip on any other database. A test like them is named Storage...Test, or its file is
# added here, and in unittest.yml (STORAGE_PATHS, storage_test): StorageTestsRunTest checks it.
FILES="$TESTS/Feature/Storage*Test.php $TESTS/Unit/Storage*Test.php $TESTS/Unit/R3MultiValueWorkflowAuthorityTest.php $TESTS/Feature/MigrateFromOldSchemaTest.php $TESTS/Feature/RestoreOldBackupsTest.php $TESTS/Feature/ImportKeyKeepsIdTest.php $TESTS/Feature/HiddenReferencesTest.php $TESTS/Feature/NumbersOfJsonTablesTest.php"

# the reason a file would skip every test on this database, known before its database is made (empty: it runs)
skip_reason() {
    case "$1" in
        StorageLargeScaleTest)
            [ "${EXMENT_TEST_LARGE_ROWS:-0}" != "0" ] || echo "EXMENT_TEST_LARGE_ROWS is not set" ;;
        StorageSqlServerIndexWarningPageTest)
            [ "$DRIVER" = "sqlsrv" ] || echo "SQL Server only, the driver is $DRIVER" ;;
    esac
}

# the files to run, after STORAGE_TEST_SKIP, STORAGE_TEST_FILTER and the ones that would only skip
candidates=""
for file in $FILES; do
    [ -f "$file" ] || continue
    name=$(basename "$file" .php)
    case " $SKIP " in *" $name "*) echo "skip   $name (STORAGE_TEST_SKIP)"; continue ;; esac
    if [ -n "$FILTER" ]; then
        case "$name" in *"$FILTER"*) ;; *) continue ;; esac
    fi
    reason=$(skip_reason "$name")
    if [ -n "$reason" ]; then
        echo "skip   $name (every test would skip: $reason)"
        continue
    fi
    candidates="$candidates $name"
done

# the deal: the heavy files first (2 each), then the others (1 each), each to the shard with the least so far
loads=""
i=1
while [ "$i" -le "$SHARD_COUNT" ]; do loads="$loads 0"; i=$((i + 1)); done
mine=" "
deal() {
    best=1
    least=""
    i=1
    for l in $loads; do
        if [ -z "$least" ] || [ "$l" -lt "$least" ]; then best=$i; least=$l; fi
        i=$((i + 1))
    done
    next=""
    i=1
    for l in $loads; do
        [ "$i" -eq "$best" ] && l=$((l + $2))
        next="$next $l"
        i=$((i + 1))
    done
    loads=$next
    [ "$best" -eq "$SHARD_INDEX" ] && mine="$mine$1 "
    return 0
}
for name in $candidates; do
    case " $HEAVY " in *" $name "*) deal "$name" 2 ;; esac
done
for name in $candidates; do
    case " $HEAVY " in *" $name "*) ;; *) deal "$name" 1 ;; esac
done
if [ "$SHARD_COUNT" -gt 1 ]; then echo "the deal (weights by shard):$loads"; fi

# the database as exment:inittest makes it, for the file $1
fresh_database() {
    if [ -n "$DUMP" ]; then
        rm -rf storage/framework/cache/data/*
        php "$TESTS/Support/restore-test-database.php" "$DUMP" > "$LOG/$1.init" 2>&1
    else
        php artisan db:wipe --force > "$LOG/$1.init" 2>&1 \
            && CACHE_STORE=file CACHE_DRIVER=file php artisan exment:inittest --yes >> "$LOG/$1.init" 2>&1
    fi
}

for file in $FILES; do
    [ -f "$file" ] || continue
    name=$(basename "$file" .php)
    case "$mine" in *" $name "*) ;; *) continue ;; esac
    started=$(date +%s)

    if ! fresh_database "$name"; then
        echo "::error::the test database could not be initialised for $name"
        tail -20 "$LOG/$name.init"
        failed=$((failed + 1))
        continue
    fi
    init_took=$(( $(date +%s) - started ))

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
    took="($(( $(date +%s) - started )) s, of which the database $init_took s)"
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
