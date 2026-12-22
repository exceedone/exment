<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\UpdateCommand;
use Exceedone\Exment\Services\Update\SiteUpgrade;
use Illuminate\Testing\PendingCommand;

/**
 * exment:update asks no question, also on a production site (APP_ENV=production) and without a
 * terminal (a pipe, cron, ssh without a terminal): running it is the choice. --force is accepted
 * (older notes and scripts) and changes nothing; "migrate" is given --force inside.
 */
class UpdateCommandForceTest extends UnitTestBase
{
    /** @var string */
    protected $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = $this->app['env'];
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->env;
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function pending(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        // artisan() answers an int only when the output is not mocked
        $this->assertInstanceOf(PendingCommand::class, $pending);
        return $pending;
    }

    public function testTheCommandHasForce(): void
    {
        $command = $this->app->make(UpdateCommand::class);
        $this->assertTrue($command->getDefinition()->hasOption('force'));
    }

    /**
     * SiteUpgrade tells the tests by the environment "testing", which these tests change.
     */
    public function testComposerIsNotRunOnTheSiteOfTheTests(): void
    {
        $this->app['env'] = 'production';

        $this->assertNotNull(SiteUpgrade::updateComposerOffReason());
    }

    public function testProductionWithoutATerminalAndWithoutForceCompletes(): void
    {
        $this->app['env'] = 'production';

        $this->pending('exment:update', ['--no-interaction' => true])
            ->doesntExpectOutputToContain('Update its database now?')
            ->assertExitCode(0)
            ->run();
    }

    public function testProductionWithForceCompletesTheSame(): void
    {
        $this->app['env'] = 'production';

        $this->pending('exment:update', ['--force' => true, '--no-interaction' => true])
            ->assertExitCode(0)
            ->run();
    }

    public function testTheCommandHasNoComposer(): void
    {
        $command = $this->app->make(UpdateCommand::class);
        $this->assertTrue($command->getDefinition()->hasOption('no-composer'));
    }
}
