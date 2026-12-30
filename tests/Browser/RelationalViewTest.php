<?php

namespace Exceedone\Exment\Tests\Browser;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;

class RelationalViewTest extends ExmentKitTestCase
{
    public function testOptInDesigner(): void
    {
        $this->login();
        $original = System::features();
        try {
            Features::save([Features::RELATIONAL_VIEWS => ['enabled' => false]]);
            $this->visit(admin_url('view/parent_table'))->dontSee('view/parent_table/relational');
            Features::save([Features::RELATIONAL_VIEWS => ['enabled' => true]]);
            $this->visit(admin_url('view/parent_table'))->see('view/parent_table/relational');
            $this->visit(admin_url('view/parent_table/relational'))->seeElement('#rv-editor')->seeElement('#rv-output');
        } finally {
            System::features($original);
            Features::reset();
        }
    }
}
