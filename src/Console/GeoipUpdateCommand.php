<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Illuminate\Console\Command;

/**
 * The data of the countries of the addresses taken again (ISS00103): every day while the access
 * by country is used. What cannot be taken leaves the last data. Not when
 * EXMENT_COUNTRY_FILTER_AUTO_UPDATE=false (a SaaS takes it once for its sites, on the host).
 */
class GeoipUpdateCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:geoip-update';

    /**
     * @var string
     */
    protected $description = 'Take again the data of the countries of the IP addresses (the tables of the regional registries).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $ok = CountryFilter::daily();
        $this->line($ok ? 'taken' : 'not taken (or not taken here): the last data stays');
        // not taken here (the setting, or a server that may not go out) is no failure
        return $ok || !CountryFilter::takesData() ? 0 : 1;
    }
}
