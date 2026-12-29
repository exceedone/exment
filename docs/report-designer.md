# Report designer development and verification

## Install and roll back

1. Back up the database and private storage of a [development installation](development.md). Resolve the package's composer.json in the host application. Reports use the existing TCPDF installation, PHP ZipArchive and brick/math 1.x (MIT). For PDF backgrounds install the optional MIT package with `composer require setasign/fpdi:^2.6.12` in the host.
2. Use a TrueType font licensed for embedding. The existing EXMENT_DOCUMENT_FONT_FILE setting and font cache apply. Refresh cached configuration, inspect embedded fonts and extract text from a test document, especially for Japanese.
3. Run `php artisan exment:update` on the test site and check migrations and published assets. The feature starts disabled. Scheduled output needs the Laravel scheduler and writable private storage.
4. Disable the feature to pause execution. Expired files are still removed. For full rollback stop the scheduler, back up data and files, and revert only the two report migrations in reverse order. The 2026_12_29_000001 migration drops report_tasks. The 000000 migration drops report_outputs, report_revisions and report_designs. Avoid rolling back an entire batch containing unrelated changes. Restore the previous application and assets and dispose of unneeded private artifacts after backup.

## Architecture and extension points

ReportDesignerController uses admin authentication and feature management. Reports locks the design row, rejects stale writes and keeps a separate published revision. Layout validates structure and references. Formula parses an allowlist of expressions. DataSource reads permission-scoped paths in batches, retaining ancestors for each detail. Aggregates over direct field references count the same parent once. ReportData matches published child reports. Printer plans pages before drawing them.

ReportEvents schedules jobs on saves and workflow actions. ReportTasks rechecks access at execution, encrypts files and verifies access and the data snapshot again on download. Optional mail goes to the operator's own address. Review retention requirements before enabling mail.

For a new component, update Layout types and allowed properties, Printer, TypeScript controls and migration mapping, Japanese and English resources, and positive and denied-access tests. For a function, update Formula arity, evaluation and ReportFormulaTest. Commit the generated JavaScript with the source.

Limits include 12 path steps, 5 subreport levels, 250 components, a 1 MiB definition and 100 PDF pages. Before increasing limits, measure row expansion, independent child totals, long text, permission changes, retries and concurrent memory. See the [browser test instructions](../tests/Browser/report/README.md).

The twelve operation settings inherit the feature and role restrictions. The bindings column on report_revisions retains labels and references for author-assisted recovery only. It never authorizes output. Split tasks use batch_id, part and parts on report_tasks. Downloads recheck the owner, published revision and underlying data.
