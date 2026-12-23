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
 * The child that reads the text of a file gets the name of the file as a name, whatever it is: a name such as
 * "--env=x.txt" (written by the person who uploaded the file) does not become an option of artisan.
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

    public function testANameThatLooksLikeAnOptionStaysAName(): void
    {
        $command = FileTextReader::command('/tmp/exm_meili_1', '--env=x.txt');
        $at = array_search(base_path('artisan'), $command, true);
        $this->assertIsInt($at);
        $arguments = array_slice($command, $at + 1);
        $this->assertSame(['exment:meili-extract-text', '--', '/tmp/exm_meili_1', '--env=x.txt'], $arguments);

        $input = $this->input($arguments);
        $this->assertSame('/tmp/exm_meili_1', $input->getArgument('path'));
        $this->assertSame('--env=x.txt', $input->getArgument('name'));
        $this->assertNull($input->getOption('env'));

        // without "--" the name would be the option --env of artisan, and the name would be missing
        $without = array_values(array_diff($arguments, ['--']));
        $this->expectException(\Symfony\Component\Console\Exception\RuntimeException::class);
        $input = $this->input($without);
        $input->validate();
    }

    public function testTheChildReadsAFileWithSuchAName(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'exm_meili_');
        $this->assertIsString($local);
        file_put_contents($local, 'the text of the file, read by the child');
        try {
            $result = FileTextReader::extract($local, '--env=x.txt');
            $this->assertIsArray($result, 'the child read the file');
            $this->assertStringContainsString('read by the child', $result[0]);
        } finally {
            @unlink($local);
        }
    }
}
