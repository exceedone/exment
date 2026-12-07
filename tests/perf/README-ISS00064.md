# ISS00064: measuring JSON or plain columns (the 4 ways)

The measurements before the plain columns become the default for new tables (7.4.0). Done on A15, on a test site
only: `bench_seed.php` drops and makes the `bench_` tables again.

## The 4 ways
| | storage | indexes |
|---|---|---|
| A | JSON (`value`) | none |
| B | JSON | the search index of today (virtual columns), 10 columns |
| C | plain columns | none |
| D | plain columns | the indexes of the index setting (StorageAutoIndexer) |

Each at 100,000 and 1,000,000 rows of `bench_order` (20 columns of the usual types, 10,000 customers).
The data comes from a fixed seed: every way has the same rows.

## The pages (bench_run.sh)
list, sort (date, amount, customer), filters (status, amount, date, customer, owner, tags, title, 3 conditions),
summaries (by status, by month, cross), keyword search, a detail page and the create form. Each page `RUNS` times
(6 by default): run 1 is cold (after `cache:clear`), the report takes the median of the others.
With `USER2` (a user limited by organization): the list, a filter and a summary as that user too.

## Steps
1. The site: the code with the storage of the plain columns (Tai's branch, on 7.4 when it is there), MySQL 8.0 or
   MariaDB 10.11, the same machine for every way. Nothing else running (no other CI, no browser tests).
2. Copy the files into the Laravel root of the php container:
   ```
   docker compose cp exment/tests/perf/. php:/var/www/exment/
   ```
   (bench_seed.php, bench_convert.php, pagebench.php, apibench.php, bench_run.sh, bench_all.sh, bench_report.php)
   From a Windows checkout the scripts may have CRLF: `docker compose exec php sed -i 's/\r$//' /var/www/exment/bench_run.sh /var/www/exment/bench_all.sh`
3. Run (1,000,000 rows take hours: run it in the background, `nohup ... &`):
   ```
   docker compose exec php bash -c 'cd /var/www/exment && SIZES="100000 1000000" RUNS=6 nohup bash bench_all.sh > bench_all.log 2>&1 &'
   ```
   A first quick check: `SIZES=1000 RUNS=2 bash bench_all.sh` (a few minutes).
4. Take `bench-report.md`, `bench-*.jsonl`, `bench-*.steps.txt` and `bench_all.log` out
   (`docker compose cp php:/var/www/exment/bench-report.md .`) and put the report in ISS00064 (Markdown).

## What to look at (the conditions before the default changes)
- C and D against A and B on the filters, the sorts and the summaries: faster in numbers. A page where C or D is
  slower than A goes to snoro.
- The conversion time and the table size (the steps rows of the report): what a site pays when it changes.
- The SQL count (A / D): the plain columns must not add queries (no N+1).
- The other conditions (the size limits of a row, ALTER on the shared database of SaaS, the official plugins that
  read `value`) are checked apart; see ISS00064.
