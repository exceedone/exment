<?php

namespace Exceedone\Exment\Tests\Browser;

class RelationalViewTest extends ExmentKitTestCase
{
    public function testOptInDesigner(): void
    {
        $this->login();
        config(['exment.relational_views' => false]);
        $this->visit(admin_url('view/parent_table'))->dontSee('view/parent_table/relational');
        config(['exment.relational_views' => true]);
        $this->visit(admin_url('view/parent_table'))->see('view/parent_table/relational');
        $this->visit(admin_url('view/parent_table/relational'))->seeElement('#rv-editor')->seeElement('#rv-output');
    }
}
