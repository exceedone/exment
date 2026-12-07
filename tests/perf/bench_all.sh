#!/usr/bin/env bash
# ISS00064: the 4 ways x the sizes, one after another, then the report.
#   A  JSON,          no search index        (bench_seed index=0)
#   B  JSON,          search index (virtual columns of today, 10 columns)   (index=1)
#   C  plain columns, no index               (index=0, then bench_convert index=0)
#   D  plain columns, the indexes of the setting (index=1, then bench_convert index=1)
#
# Run in the php container, from the Laravel root (e.g. /var/www/exment), with bench_seed.php,
# bench_convert.php, pagebench.php, apibench.php, bench_run.sh, bench_report.php and this file
# copied there. ONLY on a test site: bench_seed.php drops and makes the bench_ tables again.
#
#   SIZES="100000 1000000" [WAYS="A B C D"] [RUNS=6] [USER2=<id>] bash bench_all.sh
#
# Writes bench-<way>-<size>.jsonl (bench_run.sh), bench-<way>-<size>.steps.txt (the seed and the
# conversion, with their times) and bench-report.md (bench_report.php).
set -u
SIZES="${SIZES:-100000 1000000}"
WAYS="${WAYS:-A B C D}"
export RUNS="${RUNS:-6}"
label_of() { case "$1" in 100000) echo 100k ;; 1000000) echo 1m ;; *) echo "$1" ;; esac; }

for size in $SIZES; do
  for way in $WAYS; do
    L="$way-$(label_of "$size")"
    steps="bench-$L.steps.txt"
    : > "$steps"
    case "$way" in A|C) idx=0 ;; B|D) idx=1 ;; *) echo "unknown way $way"; exit 1 ;; esac
    echo "== $L: seed ($size rows, index=$idx)" | tee -a "$steps"
    t0=$(date +%s)
    php bench_seed.php "$size" "index=$idx" >> "$steps" 2>&1 || { echo "seed failed: see $steps"; exit 1; }
    echo "seed: $(( $(date +%s) - t0 )) s" | tee -a "$steps"
    if [ "$way" = C ] || [ "$way" = D ]; then
      echo "== $L: convert to plain columns (index=$idx)" | tee -a "$steps"
      t0=$(date +%s)
      php bench_convert.php table=bench_order "index=$idx" >> "$steps" 2>&1 || { echo "convert failed: see $steps"; exit 1; }
      echo "convert: $(( $(date +%s) - t0 )) s" | tee -a "$steps"
    fi
    # the size of the table on the disk, for the report
    php -r '
      require "vendor/autoload.php"; $app = require "bootstrap/app.php";
      $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
      $t = getDBTableName(\Exceedone\Exment\Model\CustomTable::getEloquent("bench_order"));
      $r = DB::selectOne("SELECT ROUND((data_length + index_length)/1024/1024) AS mb, ROUND(index_length/1024/1024) AS idx_mb FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", [$t]);
      echo "table_mb: " . ($r->mb ?? "?") . " (indexes " . ($r->idx_mb ?? "?") . ")\n";
    ' >> "$steps" 2>/dev/null
    echo "== $L: pages ($RUNS runs each)" | tee -a "$steps"
    LABEL="$L" bash bench_run.sh | tail -1
  done
done
php bench_report.php bench-*.jsonl > bench-report.md && echo "wrote bench-report.md"
