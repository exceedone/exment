<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\CountryFilter\CountryData;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Illuminate\Console\Command;

/**
 * The access by country (ISS00103) from the server: the way back when the administrators shut
 * themselves out (--disable), the data taken again (--update), and the state (no option).
 * EXMENT_COUNTRY_FILTER_DISABLED=true in .env also turns it off, without the database.
 */
class CountryFilterCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:country-filter {--disable : turn the filter off} {--update : take the data of the countries again}';

    /**
     * @var string
     */
    protected $description = 'The access by country: its state, turn it off (--disable), take the data again (--update).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if ($this->option('disable')) {
            CountryFilter::save(['on' => false]);
            // the section of .htaccess taken away too (not asked: the site may not answer now)
            $result = \Exceedone\Exment\Services\CountryFilter\Htaccess::write(CountryFilter::settings(), false);
            $this->info('the access by country is off' . ($result['message'] === 'removed' ? ', and its lines of .htaccess are taken away' : ''));
            return 0;
        }
        if ($this->option('update')) {
            $ok = CountryData::update();
            $this->line($ok ? 'the data of the countries was taken' : 'not taken: the last data stays');
            return $ok ? 0 : 1;
        }
        // turned off on the server (EXMENT_COUNTRY_FILTER_DISABLED) or the feature not used: the lines
        // of .htaccess go now (an administrator shut out by Apache never reaches PHP to take them away)
        if (\Exceedone\Exment\Services\CountryFilter\Htaccess::filterTurnedOff() && !is_null(\Exceedone\Exment\Services\CountryFilter\Htaccess::current())) {
            \Exceedone\Exment\Services\CountryFilter\Htaccess::write(CountryFilter::settings(), false);
            $this->info('the filter is off (EXMENT_COUNTRY_FILTER_DISABLED, or the feature not used): the lines of .htaccess are taken away');
        }
        $settings = CountryFilter::settings();
        $meta = CountryData::meta();
        $this->line('on: ' . ($settings['on'] ? 'yes' : 'no') . ', stopping now: ' . (CountryFilter::active() ? 'yes' : 'no'));
        $this->line('countries: ' . implode(',', $settings['countries']) . ', unknown pass: ' . ($settings['unknown'] ? 'yes' : 'no') . ', where: ' . $settings['scope']);
        $this->line('data: ' . (CountryData::madeAtText($meta['made_at']) ?? 'none') . ' (' . $meta['v4'] . ' IPv4 / ' . $meta['v6'] . ' IPv6 ranges)');
        return 0;
    }
}
