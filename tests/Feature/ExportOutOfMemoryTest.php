<?php

namespace Exceedone\Exment\Tests\Feature;

use Symfony\Component\Process\Process;

/**
 * An xlsx export that runs out of the memory of PHP, in a process of its own with a small memory limit: the page goes
 * back to the list with the message (CSV), a command prints it. Another error of the memory is answered as before.
 */
class ExportOutOfMemoryTest extends FeatureTestBase
{
    /**
     * What a process says that uses all its memory, to the last bytes, while an xlsx export is made (or not).
     */
    protected function runOutOfMemory(bool $console, bool $export): string
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $app->setLocale('en');
        $app->instance('request', Illuminate\Http\Request::create(admin_url('data/information') . '?view=abc&_export_=all&action=export&format=xlsx'));
        config(['session.driver' => 'array']);
        session()->start();
        register_shutdown_function(function () {
            $toastr = session('toastr');
            echo "\nTOASTR:", $toastr ? json_encode($toastr->toArray()) : 'none';
        });
        if (getenv('EXPORT_TEST') === '1') {
            Exceedone\Exment\Services\DataImportExport\ExportMemory::start();
        }
        ini_set('memory_limit', (string)(memory_get_usage(true) + 8388608));
        $all = null;
        while (true) {
            $all = [$all, str_repeat('x', 40)];
        }
        PHP;
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-r', $code], base_path(), [
            'APP_RUNNING_IN_CONSOLE' => $console ? 'true' : 'false', 'EXPORT_TEST' => $export ? '1' : '0', 'APP_DEBUG' => 'false',
        ]);
        $process->setTimeout(120);
        $process->run();
        return $process->getOutput() . $process->getErrorOutput();
    }

    public function testThePageGoesBackToTheListWithTheMessage(): void
    {
        $output = $this->runOutOfMemory(false, true);
        $this->assertMatchesRegularExpression('#Redirecting to http[^<"]*/data/information\?view=abc<#', $output);
        $this->assertMatchesRegularExpression('/TOASTR:.*not enough memory.*CSV/', $output);
    }

    public function testACommandPrintsTheMessage(): void
    {
        $output = $this->runOutOfMemory(true, true);
        $this->assertStringContainsString('Allowed memory size of', $output);
        $this->assertStringContainsString('Export it as CSV', $output);
    }

    public function testAnotherErrorOfTheMemoryIsAnsweredAsBefore(): void
    {
        $output = $this->runOutOfMemory(false, false);
        $this->assertStringNotContainsString('data/information', $output);
        $this->assertStringNotContainsString('CSV', $output);
    }
}
