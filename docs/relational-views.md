# Personal relational views

[日本語](ja/relational-views.md)

A relational view lists data from several custom tables. It stores a query definition in the current user's settings and reads the records again on each run. It does not create a database view or copy records.

## Enable the designer

Set `EXMENT_RELATIONAL_VIEWS=true` on the Laravel host, refresh cached configuration if used, and publish the assets with `php artisan exment:publish`. The feature is off by default. Open **View Setting → Relational views** on a custom table.

The designer offers tables for which the current user can view records and configure views. Each input uses the model's read scope before joining, including the inputs of outer joins. Saved queries are checked again when run. System tables, encrypted fields, files, images and rich text are excluded. Values are the stored values. Follow a reference and select its label field to see a name in place of an ID.

## Example: quantity by customer and product

1. Start at Customers. Click the customer name to add it to the output. Keep the customer ID to distinguish customers with the same name.
2. Follow the links under each card from Customers to Orders, then to Order lines and Products. Links cover one-to-many, many-to-many and single or multiple references to another table. An arrow points from a reference to its target. Each occurrence of a table has its own number.
3. Click the product name and the quantity. Select SUM for quantity. All other selected fields become grouping keys. Choose LEFT to keep customers without orders, or INNER for matching records only.
4. Use WHERE to restrict individual rows and HAVING to restrict groups. Multiple conditions are combined with AND. Use ORDER BY for the final result. Choose **Run** to see 50 rows at a time.
5. Enter a name and choose **Save personal view**. Reopen it under **Saved views** on the same starting table.

## Keys and row counts

Add another table, then drag a field from one card onto a field on the other. You can also use **Add key** and the two field selectors. Add more pairs for a compound key. All key pairs must match, in addition to any selected relationship. NULL keys do not match by equality.

The left side is the result so far. The right side is the new table. INNER keeps matching pairs, LEFT and RIGHT also keep unmatched rows on their respective sides, and FULL keeps unmatched rows from both sides. The missing side has NULL values. A WHERE condition on a field of the missing side can remove these rows. CROSS produces all pairs without a key.

Joining two detail tables can repeat quantities for each matching pair. Check IDs before aggregating. COUNT(*) counts rows, COUNT counts non-null values, and COUNT DISTINCT counts distinct non-null values. MIN and MAX are available for all fields, SUM and AVG for numbers. DISTINCT removes duplicate output rows.

**+ UNION** copies the active query. Choose another starting table if needed. Match output fields by position, count and compatible data type. UNION removes duplicates. UNION ALL retains them. The first query supplies the labels and final sort controls.

## Limits

A view accepts up to eight queries. Each allows 24 joins, 16 additional key pairs per join, 64 output fields and 64 conditions each for WHERE and HAVING. A user may save 50 definitions per starting table, up to 64 KiB of JSON each. The last accessible page is 10,000.

FULL uses a left join and the unmatched right rows combined with UNION ALL. To bound repeated expansion, another FULL is refused when the SQL of its left input reaches 64 KiB. Database limits on nesting, joins and types also apply. A page limit does not bound the number of pairs the database must process to sort or aggregate a result.
