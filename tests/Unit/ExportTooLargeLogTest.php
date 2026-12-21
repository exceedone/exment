<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Exceptions\ExportTooLargeException;
use Exceedone\Exment\Exceptions\Handler;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * An xlsx export that is not started because it is too large (ExportTooLargeException) is expected: it is logged as one
 * warning line (the table, the rows, the cells, the limit), without the stack trace, not as an error.
 */
class ExportTooLargeLogTest extends UnitTestBase
{
    /**
     * @var ExportTooLargeLogTestLogger
     */
    protected $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = new ExportTooLargeLogTestLogger();
        $this->app->instance(LoggerInterface::class, $this->logger);
    }

    public function testATooLargeExportIsOneWarningLine(): void
    {
        $exception = new ExportTooLargeException('Use CSV.', 100002, 40, 'pf_main', 614400);
        (new Handler($this->app))->report($exception);

        $this->assertCount(1, $this->logger->logs);
        [$level, $message, $context] = $this->logger->logs[0];
        $this->assertSame('warning', $level);
        $this->assertSame('[Exment] xlsx export not started (too large): table pf_main, rows 100002, columns 40, cells 4000080, limit 614400 cells, excel rows 1048576', $message);
        $this->assertArrayNotHasKey('exception', $context);
        $this->assertStringNotContainsString('#0 ', $message, 'no stack trace');
    }

    public function testWithoutATableOrALimit(): void
    {
        $exception = new ExportTooLargeException('Too many rows for Excel.', 1048580, 2);
        (new Handler($this->app))->report($exception);

        $this->assertCount(1, $this->logger->logs);
        [$level, $message] = $this->logger->logs[0];
        $this->assertSame('warning', $level);
        $this->assertSame('[Exment] xlsx export not started (too large): table -, rows 1048580, columns 2, cells 2097160, limit none, excel rows 1048576', $message);
    }
}

/**
 * Keeps what is logged.
 */
class ExportTooLargeLogTestLogger extends AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string, 2: array<mixed>}> */
    public $logs = [];

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->logs[] = [$level, (string) $message, $context];
    }
}
