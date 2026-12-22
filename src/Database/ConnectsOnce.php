<?php

namespace Exceedone\Exment\Database;

/**
 * The connector of the check of ConnectTimeout: one try. Laravel's connector tries once more when
 * the error is one of a lost connection ("Connection timed out" is one), so a host that does not
 * answer made the check wait twice its timeout.
 */
trait ConnectsOnce
{
    /**
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array<mixed> $options
     * @return \PDO
     */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        ConnectTimeout::$attempts++;
        return parent::createPdoConnection($dsn, $username, $password, $options);
    }

    /**
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array<mixed> $options
     * @return \PDO
     */
    protected function tryAgainIfCausedByLostConnection(\Throwable $e, $dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        throw $e;
    }
}
