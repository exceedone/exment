<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

/**
 * The record id in an edit URL must not break out of the HTML it is reflected into.
 *
 * Bug: the form action, the list/view/delete tool links and the delete ajax url are built from the
 * raw request path (ExmentAdminCore\Admin\Traits\Resource::getResource -> getPathInfo). admin-core
 * wrote them into HTML without escaping, so an id such as `1"><img src=1 onerror=alert(1)>` closed
 * the attribute and injected a live tag (reflected XSS reachable by a crafted link). MySQL cast the
 * id to 1, so the record loaded and the page rendered with the payload. Since the id that is not a
 * number matches no row (on every driver), such a link shows the "not found" page and no longer
 * reaches the form, so this route no longer exercises the escaping of the path in the form.
 */
class FormActionXssTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    private const PAYLOAD = '1"><img src=1 onerror=alert(31)>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * An id that is not a number is no record on any driver, so the form of that URL is never built (the request ends on the
     * "not found" page, which stops the process, so this cannot be asserted through a request): neither MySQL's cast to 1 nor
     * SQL Server's conversion error is reached.
     */
    public function testACraftedIdInThePathMatchesNoRecord(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);

        $this->assertTrue(CustomTable::isImpossibleId(self::PAYLOAD));
        $this->assertNull($table->getValueModel(self::PAYLOAD));
        $this->assertFalse($table->hasCustomValueInDB(self::PAYLOAD));
    }

    public function testANormalEditPageStillTargetsItsRecord(): void
    {
        $id = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->value('id');

        $html = (string) $this->get(admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '/' . $id . '/edit'))
            ->assertOk()->getContent();

        $action = admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '/' . $id);
        $this->assertStringContainsString('action="' . $action . '"', $html);
    }
}
