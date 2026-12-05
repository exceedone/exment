<?php

namespace Exceedone\Exment\Services\LogManagement;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Logger;

/**
 * The rows of the logs sent out of the site as they are sealed (ISS00150, stage 2), so that a copy
 * is where the site cannot change it. Only the server decides where (config exment.log_forward,
 * EXMENT_LOG_FORWARD_*): never a page of the site (a page could send the logs anywhere). A SaaS
 * keeps these keys from the tenants.
 *
 * - none (the default): not sent
 * - syslog: the syslog of the server (EXMENT_LOG_FORWARD_HOST empty), or a syslog server over UDP
 *   (EXMENT_LOG_FORWARD_HOST, EXMENT_LOG_FORWARD_PORT 514)
 * - file: one line a row in EXMENT_LOG_FORWARD_PATH (another disk, a mount...)
 *
 * A line: the table, the id, the content (as the log keeps it: the values are masked or left out
 * by the log management) and the chain.
 */
class LogForward
{
    /** @var Logger|false|null */
    protected static $logger = null;

    public static function driver(): string
    {
        $driver = strval(config('exment.log_forward.driver', 'none'));
        return in_array($driver, ['syslog', 'file'], true) ? $driver : 'none';
    }

    public static function send(string $table, int $id, string $content, string $chain): void
    {
        $logger = static::logger();
        if ($logger === null) {
            return;
        }
        try {
            $logger->info('exment-log', ['table' => $table, 'id' => $id, 'content' => $content, 'chain' => $chain]);
        } catch (\Throwable $e) {
            // a copy that cannot be sent does not stop the seal; it is still checked by the chain
            \Log::warning('[LogForward] ' . get_class($e));
        }
    }

    protected static function logger(): ?Logger
    {
        if (static::$logger === false) {
            return null;
        }
        if (static::$logger instanceof Logger) {
            return static::$logger;
        }
        try {
            $driver = static::driver();
            if ($driver === 'none') {
                static::$logger = false;
                return null;
            }
            $logger = new Logger('exment-log-forward');
            if ($driver === 'syslog') {
                $host = strval(config('exment.log_forward.host', ''));
                $handler = $host !== ''
                    ? new SyslogUdpHandler($host, intval(config('exment.log_forward.port', 514)), LOG_USER)
                    : new SyslogHandler('exment', LOG_USER);
            } else {
                $path = strval(config('exment.log_forward.path', ''));
                if ($path === '') {
                    static::$logger = false;
                    return null;
                }
                $handler = new StreamHandler($path, Logger::INFO, true, 0600);
            }
            $handler->setFormatter(new LineFormatter("%datetime% %message% %context%\n", 'Y-m-d\TH:i:sP', false, true));
            $logger->pushHandler($handler);
            return static::$logger = $logger;
        } catch (\Throwable $e) {
            \Log::warning('[LogForward] ' . get_class($e));
            static::$logger = false;
            return null;
        }
    }

    /** For the tests: the logger made again. */
    public static function reset(): void
    {
        static::$logger = null;
    }
}
