<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Auth\LoginThrottle;
use Illuminate\Console\Command;

/**
 * Clear the failed logins of a user (or of all the users), so that a user locked out
 * (EXMENT_MAX_ATTEMPTS / EXMENT_DECAY_MINUTES) can sign in again at once.
 */
class LoginUnlockCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:login-unlock {username? : the user code or the email (or the name of LDAP)} {--all : all the users}';

    /**
     * @var string
     */
    protected $description = 'Clear the failed logins of a user (or of all the users with --all), so that the user can sign in again.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if ($this->option('all')) {
            LoginThrottle::clearAll();
            $this->info('the failed logins of all the users were cleared.');
            return 0;
        }

        $username = strval($this->argument('username'));
        if ($username === '') {
            $this->error('please set the username (the user code or the email), or --all.');
            return 1;
        }

        // the name as it was typed (LDAP and the like), and the names of the user found with it
        LoginThrottle::clearName($username);
        $users = LoginThrottle::findUsers($username);
        foreach ($users as $login_user) {
            LoginThrottle::clearUser($login_user);
        }

        $this->info("the failed logins of \"{$username}\" were cleared" . (count($users) > 0 ? " (login users: " . count($users) . ")." : '.'));
        return 0;
    }
}
