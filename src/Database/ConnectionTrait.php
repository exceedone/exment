<?php

namespace Exceedone\Exment\Database;

use Closure;
use Exceedone\Exment\Database\Schema\MariaDBBuilder;
use Exceedone\Exment\Database\Schema\MySqlBuilder;
use Exceedone\Exment\Database\Schema\SqlServerBuilder;
use Exceedone\Exment\Exceptions\TransactionRolledBackException;
use Throwable;

/**
 * @method MariaDBBuilder|MySqlBuilder|SqlServerBuilder getSchemaBuilder()
 */
trait ConnectionTrait
{
    /** @var int statements running (MariaDBConnection runs the statement() of MySqlConnection) */
    protected $exmentStatementDepth = 0;

    /**
     * The error at which the database rolled back the whole transaction, which is still open for Laravel (a deadlock; on
     * SQL Server a conversion error too). Somebody may catch it and go on: such a transaction ends with an exception, not
     * with success. Cleared when the next transaction begins.
     *
     * @var Throwable|null
     */
    protected $rolledBackBy = null;

    /** @var string|null SQL Server: the id of the open transaction (isTransactionGone()) */
    private $sqlServerTransaction = null;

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
            $this->assertNotRolledBack();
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
            $this->assertNotRolledBack();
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
     * Run a statement. A save knows the state of its table by a lock in its transaction (StorageWriteGate::holding);
     * the lock is asked for again after what may have ended that transaction without Laravel noticing it:
     *  - a statement that fails: at a deadlock the database rolls back the whole transaction, and there is no
     *    event of it when somebody catches the exception of a nested one;
     *  - a statement that does not read or write rows: ALTER, CREATE and TRUNCATE commit, and COMMIT,
     *    START TRANSACTION, LOCK TABLES may be written in SQL.
     * Not seen: what a caller runs on the PDO itself (getPdo()).
     *
     * @param  string  $query
     * @param  array<mixed>  $bindings
     * @param  \Closure  $callback
     * @return mixed
     */
    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        // open for the database, not only for Laravel: an ALTER TABLE commits, and Laravel does not notice
        $open = $this->transactions > 0 && $this->rolledBackBy === null && $this->getPdo()->inTransaction();
        try {
            return $this->runQueryKeepingLocks($query, $bindings, $callback);
        } catch (Throwable $e) {
            // MySQL and MariaDB: an ALTER TABLE commits, also one that fails; that is no rollback. SQL Server has no such commit
            if ($open && ($this->getDriverName() === 'sqlsrv' || self::readsOrWritesRows(strval($query))) && $this->isTransactionGone()) {
                $this->rolledBackBy = $e;
            }
            throw $e;
        }
    }

    private static function readsOrWritesRows(string $query): bool
    {
        return in_array(self::firstWord($query), ['select', 'insert', 'update', 'delete', 'replace', 'with'], true);
    }

    /** The first word of a statement after its comments (not the ones the database runs). A statement may be megabytes long. */
    private static function firstWord(string $query): string
    {
        $found = preg_match('~^(?:[\s(]+|/\*(?!M?!).*?\*/|--(?=\s)[^\n]*\n|#[^\n]*\n)*+([a-z]+)\b~is', substr($query, 0, 2000), $m);
        return $found === 1 ? strtolower($m[1]) : '';
    }

    /**
     * Asked only after an error in an open transaction, on its own connection (no query of the page: no event, no log). MySQL
     * and MariaDB say with every answer that is no error whether a transaction is open.
     */
    private function isTransactionGone(): bool
    {
        try {
            $pdo = $this->getPdo();
            if ($this->getDriverName() === 'sqlsrv') {
                // its driver begins another transaction by itself at once: only the id tells
                return $this->sqlServerTransaction !== null && $this->sqlServerTransactionId() !== $this->sqlServerTransaction;
            }
            return $pdo->query('select 1') === false || !$pdo->inTransaction();
        } catch (Throwable) {
            return true; // no connection any more, no transaction
        }
    }

    /**
     * Nothing more can be written in a transaction the database rolled back: it would be saved by itself, without what was
     * written before. Reading goes on.
     *
     * @throws TransactionRolledBackException
     */
    public function assertNotRolledBack(): void
    {
        if ($this->rolledBackBy !== null && $this->transactions > 0) {
            throw new TransactionRolledBackException($this->rolledBackBy);
        }
    }

    /**
     * @param string $query
     * @param array<mixed> $bindings
     * @return int
     */
    public function affectingStatement($query, $bindings = [])
    {
        $this->assertNotRolledBack();
        return parent::affectingStatement($query, $bindings);
    }

    /**
     * Reading goes on in a transaction that is gone; a statement that writes and gives rows back (INSERT ... RETURNING) does not.
     *
     * @param string $query
     * @param array<mixed> $bindings
     * @param bool $useReadPdo
     * @param array<mixed> $fetchUsing
     * @return array<mixed>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        if ($this->rolledBackBy !== null && !in_array(self::firstWord($query), ['select', 'with', 'show', 'explain', 'describe'], true)) {
            $this->assertNotRolledBack();
        }
        return parent::select(...func_get_args());
    }

    /**
     * MySQL and MariaDB: not by way of statement() in Laravel.
     *
     * @param string $query
     * @param array<mixed> $bindings
     * @param string|null $sequence
     * @return bool
     */
    public function insert($query, $bindings = [], $sequence = null)
    {
        $this->assertNotRolledBack();
        return parent::insert(...func_get_args());
    }

    /**
     * In a transaction the database rolled back, one more level is only counted: its first write and its commit are the
     * exception. Were the begin itself one, the rollBack() of a "catch" around it would end the level outside of it, and the
     * outer transaction would end with success.
     *
     * @return void
     */
    public function beginTransaction()
    {
        if ($this->transactions === 0) {
            $this->rolledBackBy = null;
        }
        parent::beginTransaction();
        if ($this->transactions === 1 && $this->getDriverName() === 'sqlsrv') {
            $this->sqlServerTransaction = $this->sqlServerTransactionId();
        }
    }

    /** @return void */
    protected function createTransaction()
    {
        // a savepoint would begin nothing: there is no transaction in the database any more
        if ($this->transactions > 0 && $this->rolledBackBy !== null) {
            return;
        }
        parent::createTransaction();
    }

    /** Needs no permission. Null where it cannot be asked (before SQL Server 2016): there, all stays as it was. */
    private function sqlServerTransactionId(): ?string
    {
        try {
            $answer = $this->getPdo()->query('select current_transaction_id()');
            return $answer === false ? null : strval($answer->fetchColumn());
        } catch (Throwable) {
            return null;
        }
    }

    /** @return void */
    public function commit()
    {
        try {
            $this->assertNotRolledBack();
        } catch (TransactionRolledBackException $e) {
            // the outermost end: rolled back for Laravel too, so that what waits for the commit is dropped
            if ($this->transactions === 1) {
                $this->rollBack(0);
            }
            throw $e;
        }
        parent::commit();
    }

    /**
     * End a transaction the database rolled back and nobody ended (begun by hand): before the page of an error is made and its
     * session written, and before the next job of a queue worker.
     */
    public function endRolledBackTransaction(): void
    {
        if ($this->rolledBackBy !== null && $this->transactions > 0) {
            $this->rollBack(0);
        }
    }

    /**
     * @param int $toLevel
     * @return void
     */
    protected function performRollBack($toLevel)
    {
        // the savepoints are gone with the transaction: "ROLLBACK TO SAVEPOINT" would fail, and the level would stay
        if ($toLevel > 0 && $this->rolledBackBy !== null) {
            return;
        }
        parent::performRollBack($toLevel);
    }

    /**
     * @param int $currentAttempt
     * @param int $maxAttempts
     * @return void
     */
    protected function handleTransactionException(Throwable $e, $currentAttempt, $maxAttempts)
    {
        // an inner level is not tried again, and the outer one gets the exception as it is (Laravel would wrap it, without its code)
        if ($e instanceof TransactionRolledBackException && $this->transactions > 1) {
            $this->rollBack();
            throw $e;
        }
        parent::handleTransactionException($e, $currentAttempt, $maxAttempts);
    }

    /**
     * @param string $query
     * @param array<mixed> $bindings
     * @return mixed
     */
    private function runQueryKeepingLocks($query, $bindings, Closure $callback)
    {
        if (!\Exceedone\Exment\Services\Storage\StorageWriteGate::keepsLocks()) {
            return parent::runQueryCallback($query, $bindings, $callback);
        }
        $keeps = false;
        try {
            $result = parent::runQueryCallback($query, $bindings, $callback);
            // with a ";" there may be more statements in it
            $keeps = self::readsOrWritesRows(strval($query))
                && strpos($query, ';') === false;
            return $result;
        } finally {
            if (!$keeps) {
                \Exceedone\Exment\Services\Storage\StorageWriteGate::forgetLocks();
            }
        }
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
            $this->assertNotRolledBack();
            $this->beginTransaction();

            // We'll simply execute the given callback within a try / catch block and if we
            // catch any exception we can rollback this transaction so that none of this
            // gets actually persisted to a database or stored in a permanent fashion.
            try {
                $callbackResult = $callback($this);
                // an error in it was caught, and at that error the database had rolled back everything
                $this->assertNotRolledBack();
            }

            // If we catch an exception we'll rollback this transaction and try again if we
            // are not out of attempts. If we are out of attempts we will just throw the
            // exception back out, and let the developer handle an uncaught exception.
            catch (Throwable $e) {
                //CUSTOMIZED.
                // A nested transaction, and a DDL statement in it ended all of them (MySQL / MariaDB): there is no savepoint
                // to go back to. Going back to it hid $e behind "SAVEPOINT trans2 does not exist". (A deadlock ends them too:
                // handleTransactionException() knows it.)
                if ($this->transactions > 1 && !$this->getPdo()->inTransaction() && !$this->causedByConcurrencyError($e)) {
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
