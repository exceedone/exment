<?php

namespace Exceedone\Exment\DashboardBoxItems\SystemItems;

class Guideline
{
    /**
     * get header
     */
    // @phpstan-ignore-next-line
    public function header()
    {
        return null;
    }

    /**
     * get footer
     */
    // @phpstan-ignore-next-line
    public function footer()
    {
        return null;
    }

    /**
     * get html body
     */
    // @phpstan-ignore-next-line
    public function body()
    {
        // a system administrator of a site with no table of its own: 3 ways to start
        $steps = \Exceedone\Exment\Services\DashboardGuide::firstSteps();
        // @phpstan-ignore-next-line
        return view('exment::dashboard.system.guideline', ['steps' => $steps])->render() ?? null;
    }
}
