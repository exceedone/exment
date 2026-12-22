<?php

namespace Exceedone\Exment\Services\DataImportExport;

use Illuminate\Foundation\Bootstrap\HandleExceptions;

/**
 * An xlsx export that stops on the memory limit of PHP says so and names CSV (Exment::error, the commands). Laravel
 * keeps 32 KB to answer an error with, which is not always enough for a page: the user got an empty one.
 */
class ExportMemory
{
    /** what is kept for the answer: Laravel gives it back first when the memory has run out */
    protected const RESERVE = 4194304;

    /** @var string|null the message while an xlsx export is made in memory (read now: the texts of a language need memory too) */
    protected static $message = null;

    public static function start(): void
    {
        static::$message = strval(exmtrans('custom_value.export_xlsx_out_of_memory'));
        // the first call of a method needs memory: call it now (no error: it only gives the reserve back), so that the
        // call at the end needs none before the reserve is given back
        (new HandleExceptions())->handleShutdown();
        HandleExceptions::$reservedMemory = str_repeat('x', static::RESERVE);
    }

    public static function end(): void
    {
        static::$message = null;
        HandleExceptions::$reservedMemory = str_repeat('x', 32768);
    }

    /**
     * The message when this is the error of an xlsx export the memory was not enough for, or null.
     */
    public static function message(\Throwable $e): ?string
    {
        return strpos($e->getMessage(), 'Allowed memory size of') === 0 ? static::$message : null;
    }
}
