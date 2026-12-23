<?php

namespace Exceedone\Exment\Database;

use Closure;
use Exceedone\Exment\Database\Schema\MariaDBBuilder;
use Exceedone\Exment\Database\Schema\MySqlBuilder;
use Exceedone\Exment\Database\Schema\SqlServerBuilder;
use Throwable;

/**
 * @method MariaDBBuilder|MySqlBuilder|SqlServerBuilder getSchemaBuilder()
 */
trait ConnectionTrait
{
    /** @var int statements running (MariaDBConnection runs the statement() of MySqlConnection) */
    protected $exmentStatementDepth = 0;

    /**
     * Execute an SQL statement. A statement that changes the schema (Schema::create / table /
     * drop, the migrations, the columns of Exment) gives the schema a new version: the columns
     * kept by hasColumn() are read again (SchemaColumns).
     *
     * @param  string  $query
     * @param  array<mixed>  $bindings
     * @return bool
     */
    public function statement($query, $bindings = [])
    {
        $this->exmentStatementDepth++;
        try {
            $result = parent::statement($query, $bindings);
        } finally {
            $this->exmentStatementDepth--;
        }
        if ($this->exmentStatementDepth === 0 && \Exceedone\Exment\Services\SchemaColumns::changesSchema(strval($query))) {
            \Exceedone\Exment\Services\SchemaColumns::changed();
        }
        return $result;
    }

    /**
     * Run a raw, unprepared query (see statement()).
     *
     * @param  string  $query
     * @return bool
     */
    public function unprepared($query)
    {
        $this->exmentStatementDepth++;
        try {
            /** @phpstan-ignore argument.type (the query of the caller, passed on as it is) */
            $result = parent::unprepared($query);
        } finally {
            $this->exmentStatementDepth--;
        }
        if ($this->exmentStatementDepth === 0 && \Exceedone\Exment\Services\SchemaColumns::changesSchema(strval($query))) {
            \Exceedone\Exment\Services\SchemaColumns::changed();
        }
        return $result;
    }

    /**
     * Get a new query builder instance.
     *
     * @return \Exceedone\Exment\Database\Query\ExtendedBuilder
     */
    // @phpstan-ignore-next-line
    public function query()
    {
        return new \Exceedone\Exment\Database\Query\ExtendedBuilder(
            $this,
            $this->getQueryGrammar(),
            $this->getPostProcessor()
        );
    }

    /**
     * Get database version.
     *
     * @return string
     */
    public function getVersion()
    {
        return $this->getSchemaBuilder()->getVersion();
    }

    /**
     * Check mariadb
     *
     * @return bool
     */
    public function isMariaDB()
    {
        return $this->getSchemaBuilder()->isMariaDB();
    }

    /**
     * Check SqlServer
     *
     * @return bool
     */
    public function isSqlServer()
    {
        return $this->getSchemaBuilder()->isSqlServer();
    }

    // @phpstan-ignore-next-line
    public function canConnection()
    {
        try {
            $this->getSchemaBuilder()->getVersion();
            return true;
        } catch (\Exception $ex) {
            return false;
        }
    }


    /**
     * Execute a Closure within a transaction.
     * *PHP8 checks transactions, and if already closed transaction, throw exception. So we need other functions.
     *
     * *COPIED from Illuminate\Database\Concerns\ManagesTransactions*
     *
     * @param  \Closure  $callback
     * @param  int  $attempts
     * @return mixed
     *
     * @throws \Throwable
     */
    public function transaction(Closure $callback, $attempts = 1)
    {
        for ($currentAttempt = 1; $currentAttempt <= $attempts; $currentAttempt++) {
            $this->beginTransaction();

            // We'll simply execute the given callback within a try / catch block and if we
            // catch any exception we can rollback this transaction so that none of this
            // gets actually persisted to a database or stored in a permanent fashion.
            try {
                $callbackResult = $callback($this);
            }

            // If we catch an exception we'll rollback this transaction and try again if we
            // are not out of attempts. If we are out of attempts we will just throw the
            // exception back out, and let the developer handle an uncaught exception.
            catch (Throwable $e) {
                //CUSTOMIZED.
                // A nested transaction, and a DDL statement in it ended all of them (MySQL / MariaDB): there is no savepoint
                // to go back to. Going back to it hid $e behind "SAVEPOINT trans2 does not exist".
                if ($this->transactions > 1 && !$this->getPdo()->inTransaction()) {
                    $this->transactions--;
                    /** @phpstan-ignore-next-line Using nullsafe method call on non-nullable type Illuminate\Database\DatabaseTransactionsManager. Use -> instead. */
                    $this->transactionsManager?->rollback($this->getName(), $this->transactions);
                    $this->fireConnectionEvent('rollingBack');
                    throw $e;
                }

                $this->handleTransactionException(
                    $e,
                    $currentAttempt,
                    $attempts
                );

                continue;
            }

            try {
                //CUSTOMIZED.
                // If not already transaction, re-set pdo.
                if (!($this->getPdo()->inTransaction())) {
                    $this->setPdo($this->getPdo());
                }

                if ($this->transactions == 1) {
                    $this->fireConnectionEvent('committing');
                    $this->getPdo()->commit();
                }

                [$levelBeingCommitted, $this->transactions] = [
                    $this->transactions,
                    max(0, $this->transactions - 1),
                ];

                /** @phpstan-ignore-next-line Using nullsafe method call on non-nullable type Illuminate\Database\DatabaseTransactionsManager. Use -> instead. */
                $this->transactionsManager?->commit(
                    $this->getName(),
                    $levelBeingCommitted,
                    $this->transactions
                );
            } catch (Throwable $e) {
                $this->handleCommitTransactionException(
                    $e,
                    $currentAttempt,
                    $attempts
                );

                continue;
            }

            $this->fireConnectionEvent('committed');

            return $callbackResult;
        }
    }
}
