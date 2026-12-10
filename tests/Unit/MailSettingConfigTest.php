<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\Initialize;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * The SMTP settings of the system setting page and the config of the "smtp" mailer.
 *
 * Without a saved value, the page shows the config of .env: mail.mailers.smtp.* (Laravel 7 and
 * later), or mail.* of a config/mail.php of Laravel 6 or before. The values saved on the page are
 * used to send (they win over .env), and .env is kept when nothing is saved.
 */
class MailSettingConfigTest extends UnitTestBase
{
    use DatabaseTransactions;

    private const KEYS = [
        'system_mail_host',
        'system_mail_port',
        'system_mail_username',
        'system_mail_password',
        'system_mail_encryption',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('exment.mail_setting_env_force', false);
        Config::set('mail.driver', null);
        Config::set('mail.host', null);
        Config::set('mail.port', null);
        Config::set('mail.username', null);
        Config::set('mail.password', null);
        Config::set('mail.encryption', null);
        $this->setEnvSmtp('smtp');
        // nothing saved on the page (rolled back with the transaction)
        System::whereIn('system_name', self::KEYS)->delete();
        System::clearCache();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        app('mail.manager')->purge('smtp');
        parent::tearDown();
    }

    public function testThePageShowsTheSmtpMailerOfTheConfig(): void
    {
        $values = System::get_system_values(['advanced', 'notify']);

        $this->assertSame('smtp.env.example.com', $values['system_mail_host']);
        $this->assertSame(2525, $values['system_mail_port']);
        $this->assertSame('env-user', $values['system_mail_username']);
        $this->assertSame('tls', $values['system_mail_encryption']);
        // the password of .env is not put on the page
        $this->assertNotSame('env-secret', $values['system_mail_password']);
    }

    public function testThePageShowsAConfigOfLaravel6OrBefore(): void
    {
        Config::set('mail.mailers', null);
        Config::set('mail.default', null);
        Config::set('mail.driver', 'smtp');
        Config::set('mail.host', 'smtp.old.example.com');
        Config::set('mail.port', 465);
        Config::set('mail.username', 'old-user');
        Config::set('mail.encryption', 'ssl');
        System::clearCache();

        $this->assertSame('smtp.old.example.com', System::system_mail_host());
        $this->assertSame(465, System::system_mail_port());
        $this->assertSame('old-user', System::system_mail_username());
        $this->assertSame('ssl', System::system_mail_encryption());
    }

    public function testNothingIsShownWhenAnotherMailerSends(): void
    {
        Config::set('mail.default', 'log');
        System::clearCache();

        $this->assertNull(System::system_mail_host());
        $this->assertNull(System::system_mail_port());
        $this->assertNull(System::system_mail_username());
        $this->assertNull(System::system_mail_encryption());
    }

    public function testTheValuesSavedOnThePageAreShown(): void
    {
        $this->saveOnThePage();

        $this->assertSame('smtp.page.example.com', System::system_mail_host());
        $this->assertSame('587', strval(System::system_mail_port()));
        $this->assertSame('page-user', System::system_mail_username());
        $this->assertSame('page-secret', System::system_mail_password());
    }

    public function testTheValuesSavedOnThePageAreUsedToSend(): void
    {
        $this->saveOnThePage();

        Initialize::initializeConfig();

        $this->assertSame('smtp', Config::get('mail.default'));
        $this->assertSame('smtp.page.example.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame('587', strval(Config::get('mail.mailers.smtp.port')));
        $this->assertSame('page-user', Config::get('mail.mailers.smtp.username'));
        $this->assertSame('page-secret', Config::get('mail.mailers.smtp.password'));

        // the mailer made from the config
        app('mail.manager')->purge('smtp');
        $transport = Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame('page-user', $transport->getUsername());
        $this->assertSame('page-secret', $transport->getPassword());
        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame('smtp.page.example.com', $stream->getHost());
        $this->assertSame(587, $stream->getPort());
    }

    public function testTheConfigIsKeptWhenNothingIsSaved(): void
    {
        Initialize::initializeConfig();

        $this->assertSame('smtp', Config::get('mail.default'));
        $this->assertSame('smtp.env.example.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame(2525, Config::get('mail.mailers.smtp.port'));
        $this->assertSame('env-user', Config::get('mail.mailers.smtp.username'));
        $this->assertSame('env-secret', Config::get('mail.mailers.smtp.password'));
    }

    public function testTheLogMailerIsKeptWhenOnlyDotEnvHasAHost(): void
    {
        // #1748 switches "log" to "smtp" for a host saved on the page, not for the one of .env
        $this->setEnvSmtp('log');
        System::clearCache();

        Initialize::initializeConfig();

        $this->assertSame('log', Config::get('mail.default'));
        $this->assertSame('smtp.env.example.com', Config::get('mail.mailers.smtp.host'));
    }

    public function testDotEnvWinsWhenItIsForced(): void
    {
        $this->saveOnThePage();
        Config::set('exment.mail_setting_env_force', true);

        Initialize::initializeConfig();

        $this->assertSame('smtp.env.example.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame('env-user', Config::get('mail.mailers.smtp.username'));
    }

    private function setEnvSmtp(string $default): void
    {
        Config::set('mail.default', $default);
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'host' => 'smtp.env.example.com',
            'port' => 2525,
            'encryption' => 'tls',
            'username' => 'env-user',
            'password' => 'env-secret',
            'timeout' => null,
        ]);
    }

    private function saveOnThePage(): void
    {
        System::system_mail_host('smtp.page.example.com');
        System::system_mail_port('587');
        System::system_mail_username('page-user');
        System::system_mail_password('page-secret');
        System::clearCache();
    }
}
