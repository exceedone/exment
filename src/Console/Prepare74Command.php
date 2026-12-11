<?php

namespace Exceedone\Exment\Console;

/**
 * The old name of exment:prepare-upgrade (from 7.3.x, when the next major version was called 7.4):
 * kept so that the steps already written still work, hidden from "php artisan list".
 * It does the same (it sets the composer.json to the next major version, PrepareUpgrade::EXMENT).
 */
class Prepare74Command extends PrepareUpgradeCommand
{
    /** the old name of the command */
    public const NAME = 'exment:prepare-74';

    /**
     * @var bool
     */
    protected $hidden = true;
}
