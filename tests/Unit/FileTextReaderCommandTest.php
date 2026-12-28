<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\MeiliExtractTextCommand;
use Exceedone\Exment\Services\Meili\FileTextReader;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Tests\TestCase;

/**
 * The child that reads the text of a file gets the name of the file as a name, whatever it is, also one that looks
 * like an option of the command.
 */
class FileTextReaderCommandTest extends TestCase
{
    /**
     * The input of artisan for the arguments after "artisan", with the definition of the command and the options of
     * every command of artisan (--env among them).
     *
     * @param array<int, string> $arguments
     */
    protected function input(array $arguments): ArgvInput
    {
        $definition = new InputDefinition([new InputArgument('command', InputArgument::REQUIRED), new InputOption('env', null, InputOption::VALUE_OPTIONAL)]);
        $command = new MeiliExtractTextCommand();
        $definition->addArguments($command->getDefinition()->getArguments());
        $definition->addOptions($command->getDefinition()->getOptions());
        return new ArgvInput(array_merge(['artisan'], $arguments), $definition);
    }

    public function testNoArgumentOfTheChildBeginsWithADash(): void
    {
        $command = FileTextReader::command('/tmp/exm_meili_1', '--env=x.txt');
        $at = array_search(base_path('artisan'), $command, true);
        $this->assertIsInt($at);
        $arguments = array_slice($command, $at + 1);
        foreach ($arguments as $argument) {
            if ($argument !== '--') {
                $this->assertStringStartsNotWith('-', $argument, 'no argument of the child begins with "-"');
            }
        }
        // as Laravel looks for the environment: not there
        $this->assertFalse((new ArgvInput(array_merge(['artisan'], $arguments)))->hasParameterOption('--env'));

        $input = $this->input($arguments);
        $this->assertSame('/tmp/exm_meili_1', $input->getArgument('path'));
        $this->assertSame(FileTextReader::NAME_PREFIX . '--env=x.txt', $input->getArgument('name'));
        $this->assertNull($input->getOption('env'));
    }

    /**
     * With a file ".env.x.txt" there (it would be read as the environment "x.txt"), the child still reads the
     * file with the ordinary environment: that file is broken, and the child would stop if it read it.
     */
    public function testTheChildReadsAFileWithSuchANameInTheOrdinaryEnvironment(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'exm_meili_');
        $this->assertIsString($local);
        file_put_contents($local, 'the text of the file, read by the child');
        $envFile = base_path('.env.x.txt');
        $this->assertFileDoesNotExist($envFile);
        file_put_contents($envFile, "BROKEN=\"never closed\n");
        try {
            $result = FileTextReader::extract($local, '--env=x.txt');
            $this->assertIsArray($result, 'the child read the file (without the environment of the name)');
            $this->assertStringContainsString('read by the child', $result[0]);
        } finally {
            @unlink($local);
            @unlink($envFile);
        }
    }
}
