<?php

namespace Exceedone\Exment\Services\Sales;

/**
 * Copying a sales document into the next one (ISS02990, S4): quote → order, quote → invoice,
 * order → delivery note, order → invoice, delivery note → invoice, invoice → receipt. They are
 * copies of Exment (custom_copies of the sales pack): a button on the document, and the next one
 * opens with the customer, the subject, the reference to where it came from and its lines; its
 * number, its date and its totals are given when it is saved (DocumentAutoValues).
 *
 * The suuids of the copies of the pack (templates/sales_pack/config.json): a site that has the pack
 * gets them once (FeaturePacks::ADDED_COPIES, 7.3.1). A copy of the lines comes before the copy
 * of its document, which names it by its suuid (options.child_copy_suuid).
 */
class SalesConversions
{
    public const SUUIDS = [
        // the lines
        'a7c31e0b5d2f4e6a9b10',
        'b8d42f1c6e3a5f7b0c21',
        'c9e5301d7f4b6a8c1d32',
        'd0f6412e8a5c7b9d2e43',
        'e1a7523f9b6d8c0e3f54',
        // the documents
        'f2b8634a0c7e9d1f4a65',
        'a3c9745b1d8f0e2a5b76',
        'b4d0856c2e9a1f3b6c87',
        'c5e1967d3f0b2a4c7d98',
        'd6f2a78e4a1c3b5d8e09',
        'e7a3b89f5b2d4c6e9f1a',
    ];
}
