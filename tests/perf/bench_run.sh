#!/usr/bin/env bash
# The measurements of the storage of the values (JSON or plain columns), after bench_seed.php.
# Run in the php container, from the Laravel root, with bench_seed.php, pagebench.php,
# apibench.php and bench_views.json there:
#   LABEL=A-100k [RUNS=6] [USER2=<id of a user limited by organization>] bash bench_run.sh
# Writes bench-$LABEL.jsonl: per page, RUNS lines ("run": 1 is cold, after cache:clear).
set -u
LABEL="${LABEL:?A-100k, B-100k, D-1m ...}"
RUNS="${RUNS:-6}"
OUT="bench-${LABEL}.jsonl"
: > "$OUT"
V() { php -r '$j=json_decode(file_get_contents("bench_views.json"),true); echo $j["views"][$argv[1]] ?? "";' "$1"; }
PAGES=()
for v in list sort_date sort_amount sort_customer f_status f_amount f_date f_customer f_owner f_tags f_title f_and3 sum_status sum_month sum_cross; do
  PAGES+=("$v|data/bench_order?view=$(V $v)")
done
PAGES+=("keyword|search?query=%E4%BF%9D%E5%AE%88&table_name=bench_order")
PAGES+=("detail|data/bench_order/$(php -r 'echo json_decode(file_get_contents("bench_views.json"),true)["detail_id"];')")
PAGES+=("create_form|data/bench_order/create")
measure() { # name, path, user
  local name="$1" path="$2" user="$3"
  php artisan cache:clear >/dev/null 2>&1
  for i in $(seq 1 "$RUNS"); do
    line=$(PAGEBENCH_USER="$user" APIBENCH_PREFIX="${APIBENCH_PREFIX-admin}" php pagebench.php GET "$path" 2>/dev/null | tail -1)
    printf '{"label":"%s","name":"%s","user":%s,"run":%d,"r":%s}\n' "$LABEL" "$name" "$user" "$i" "${line:-null}" >> "$OUT"
  done
  echo "$name done"
}
# one request first: the first open of a table makes its form (not measured)
PAGEBENCH_USER=1 php pagebench.php GET "data/bench_order" >/dev/null 2>&1
for p in "${PAGES[@]}"; do measure "${p%%|*}" "${p#*|}" 1; done
if [ -n "${USER2:-}" ]; then
  for v in list f_status sum_status; do measure "limited_$v" "data/bench_order?view=$(V $v)" "$USER2"; done
fi
echo "wrote $OUT"
