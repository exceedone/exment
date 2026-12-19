<?php

namespace Exceedone\Exment\Exceptions;

/**
 * The type of a column of a table stored in typed columns cannot change (PhysicalColumnLifecycle; TemplateImporter checks
 * a template before it writes anything). reason() is one plain sentence for the screen, in the user's language; the
 * details (table, column, the internal reason) are for the log only.
 */
class StorageTypeChangeRefusedException extends StorageConversionException
{
}
