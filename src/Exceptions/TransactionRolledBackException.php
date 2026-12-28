<?php

namespace Exceedone\Exment\Exceptions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;

/**
 * The database rolled back the whole open transaction at an error (a deadlock) that somebody caught: what was written before
 * it is gone, so the transaction can neither go on nor be committed. The message is for the person who saved; the error
 * itself is the previous exception. After a deadlock the code is the one of a deadlock (40001), so that a transaction with
 * attempts is tried again.
 */
class TransactionRolledBackException extends \PDOException
{
    public function __construct(\Throwable $cause)
    {
        parent::__construct(strval(exmtrans('error.transaction_rolled_back')), 0, $cause);
        if (Container::getInstance()->make(ConcurrencyErrorDetector::class)->causedByConcurrencyError($cause)) {
            $this->code = '40001';
        }
    }

    /**
     * For code that catches every error and goes on (a notification, an automation): when the database rolled back the open
     * transaction, there is nothing to go on with.
     *
     * @throws self
     */
    public static function throwIfRolledBack(): void
    {
        $connection = DB::connection();
        if (method_exists($connection, 'assertNotRolledBack')) {
            $connection->assertNotRolledBack();
        }
    }

    /**
     * End the transactions the database rolled back and nobody ended (ConnectionTrait::endRolledBackTransaction()). Never
     * throws: the page of an error is made after it, and a queue worker goes on after it. Where the connection was lost, the
     * ROLLBACK fails too.
     */
    public static function endAll(): void
    {
        foreach (DB::getConnections() as $connection) {
            if (method_exists($connection, 'endRolledBackTransaction')) {
                try {
                    $connection->endRolledBackTransaction();
                } catch (\Throwable) {
                    $connection->disconnect(); // the next query makes a new one, with no transaction
                }
            }
        }
    }
}
